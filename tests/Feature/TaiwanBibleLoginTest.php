<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\TaiwanBibleLogin;
use App\Notifications\TaiwanBibleLinked;
use App\Support\AccountDeleter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// D-10 台灣聖經網登入（熊叔叔 12/12 TG 甲「新版也要做台灣聖經網登入」；Asana 1221669085945998）
class TaiwanBibleLoginTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = random_bytes(32);
        config(['loveuno.taiwanbible_key' => bin2hex($this->key)]);
    }

    private function member(string $email = 'm@example.com'): User
    {
        $u = User::factory()->create(['email' => $email, 'password' => 'secret-pass-1']);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    private function token(array $over = [], ?string $key = null): string
    {
        return TaiwanBibleLogin::makeToken($key ?? $this->key, array_merge([
            'v' => 1, 'aud' => 'loveuno', 'u' => 'tbUser', 'e' => 'm@example.com', 't' => time(), 'n' => bin2hex(random_bytes(16)),
        ], $over));
    }

    private function link(User $u, string $tb = 'tbUser'): void
    {
        DB::table('taiwanbible_links')->insert(['u' => $tb, 'user_id' => $u->id, 'created_at' => now()]);
    }

    /** 跟瀏覽器一樣走完：別的網站送表單 → 中轉頁 → 本站自己再送一次 */
    private function viaForm(array $data, string $path = '/'): TestResponse
    {
        $r = $this->post($path, $data);
        if ($r->getStatusCode() !== 200) {
            return $r;
        }
        $this->assertMatchesRegularExpression('/name="tbt" value="([^"]+)"/', $r->getContent());
        preg_match('/name="tbt" value="([^"]+)"/', $r->getContent(), $m);

        return $this->post('/auth/taiwanbible/enter', ['tbt' => html_entity_decode($m[1])], ['Sec-Fetch-Site' => 'same-origin']);
    }

    public function test_form_from_other_site_only_gets_hop_page_without_cookies(): void
    {
        $u = $this->member();
        $this->link($u);
        foreach (['/', '/auth/taiwanbible'] as $path) {
            $tok = $this->token();
            $r = $this->post($path, ['tbt' => $tok])->assertOk();
            $this->assertSame([], $r->headers->getCookies()); // 不發 session cookie，才不會蓋掉原本的登入
            $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
            $this->assertSame('same-origin', $r->headers->get('Referrer-Policy'));
            $this->assertSame('DENY', $r->headers->get('X-Frame-Options'));
            $this->assertSame("frame-ancestors 'none'", $r->headers->get('Content-Security-Policy'));
            $r->assertSee('action="/auth/taiwanbible/enter"', false)->assertSee('value="' . $tok . '"', false);
            $this->assertGuest();
        }
        $this->assertSame(0, DB::table('taiwanbible_nonces')->count()); // 代碼還沒用掉
    }

    public function test_hop_rejects_anything_that_is_not_a_token(): void
    {
        foreach ([null, '', 'abc', ['a'], 'a.b"><script>', str_repeat('a', 2047) . '.b'] as $bad) {
            $this->post('/', ['tbt' => $bad])->assertRedirect(route('home'));
        }
        $this->post('/')->assertRedirect(route('home'));
    }

    public function test_enter_only_accepts_our_own_form(): void
    {
        $u = $this->member();
        $this->link($u);
        $tok = $this->token();
        $own = rtrim(config('app.url'), '/');
        foreach ([[], ['Sec-Fetch-Site' => 'cross-site'], ['Sec-Fetch-Site' => 'same-site'], ['Sec-Fetch-Site' => 'none'],
            ['Origin' => 'https://evil.example'], ['Origin' => 'null'], ['Sec-Fetch-Site' => 'cross-site', 'Origin' => $own]] as $h) {
            $this->flushHeaders()->post('/auth/taiwanbible/enter', ['tbt' => $tok], $h)->assertRedirect(route('home'));
            $this->assertGuest();
        }
        $this->assertSame(0, DB::table('taiwanbible_nonces')->count());
        // 舊瀏覽器沒有 Sec-Fetch-Site，Origin 是本站就收
        $this->flushHeaders()->post('/auth/taiwanbible/enter', ['tbt' => $tok], ['Origin' => $own])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
    }

    public function test_bound_user_logs_in_via_post_root(): void
    {
        $u = $this->member();
        $this->link($u);
        $this->viaForm(['tbt' => $this->token()])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
        $this->assertNotNull(DB::table('taiwanbible_links')->where('u', 'tbUser')->value('last_login_at'));
        $this->assertNotNull($u->fresh()->last_login_at); // Login 事件照常記
    }

    public function test_bound_user_logs_in_via_auth_path_and_get_transition(): void
    {
        $u = $this->member();
        $this->link($u);
        $this->viaForm(['tbt' => $this->token()], '/auth/taiwanbible')->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
        auth()->logout();
        $this->flushSession();
        $this->get('/?tbt=' . $this->token())->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
    }

    public function test_email_in_token_is_ignored_for_bound_user(): void
    {
        $u = $this->member();
        $this->member('other@example.com');
        $this->link($u);
        $this->viaForm(['tbt' => $this->token(['e' => 'other@example.com'])]);
        $this->assertAuthenticatedAs($u);
    }

    /** @return array<string, array{0: callable}> */
    public static function badTokens(): array
    {
        return [
            'wrong key' => [fn ($t) => $t->token([], random_bytes(32))],
            'tampered payload' => [function ($t) {
                [$p, $s] = explode('.', $t->token());
                $json = json_decode(TaiwanBibleLogin::b64urlDecode($p), true);
                $json['u'] = 'someoneElse';

                return TaiwanBibleLogin::b64urlEncode(json_encode($json)) . '.' . $s;
            }],
            'expired' => [fn ($t) => $t->token(['t' => time() - 121])],
            'future' => [fn ($t) => $t->token(['t' => time() + 121])],
            't as string' => [fn ($t) => $t->token(['t' => (string) time()])],
            'aud' => [fn ($t) => $t->token(['aud' => 'books'])],
            'v' => [fn ($t) => $t->token(['v' => 2])],
            'nonce format' => [fn ($t) => $t->token(['n' => 'XYZ'])],
            'u control char' => [fn ($t) => $t->token(['u' => "tb\nUser"])],
            'u too long' => [fn ($t) => $t->token(['u' => str_repeat('a', 65)])],
            'u padded' => [fn ($t) => $t->token(['u' => ' tbUser'])],
            'two dots' => [fn ($t) => $t->token() . '.x'],
            'padding char' => [fn ($t) => $t->token() . '='],
            'too long' => [fn ($t) => str_repeat('a', 2049) . '.b'],
            'array' => [fn ($t) => ['x']],
        ];
    }

    #[DataProvider("badTokens")]
    public function test_bad_tokens_do_not_log_in(callable $make): void
    {
        $u = $this->member();
        $this->link($u);
        $this->link($this->member('x@example.com'), 'someoneElse');
        $this->viaForm(['tbt' => $make($this)])->assertRedirect(route('home'));
        $this->assertGuest();
        $this->assertNull(session(TaiwanBibleLogin::SESSION_KEY));
    }

    public function test_replay_is_rejected(): void
    {
        $u = $this->member();
        $this->link($u);
        $tok = $this->token();
        $this->viaForm(['tbt' => $tok]);
        $this->assertAuthenticatedAs($u);
        auth()->logout();
        $this->flushSession();
        $this->viaForm(['tbt' => $tok]);
        $this->assertGuest();
    }

    public function test_feature_off_without_key(): void
    {
        $u = $this->member();
        $this->link($u);
        $tok = $this->token();
        config(['loveuno.taiwanbible_key' => '']);
        $this->viaForm(['tbt' => $tok])->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_suspended_or_deleted_bound_user_not_logged_in(): void
    {
        $u = $this->member();
        $this->link($u);
        $u->forceFill(['suspended_at' => now()])->save();
        $this->viaForm(['tbt' => $this->token()]);
        $this->assertGuest();
        $u->forceFill(['suspended_at' => null, 'deleted_at' => now()])->save();
        $this->viaForm(['tbt' => $this->token()]);
        $this->assertGuest();
    }

    public function test_beta_not_invited_bound_user_not_logged_in(): void
    {
        $u = $this->member();
        $this->link($u);
        $u->forceFill(['beta_invited_at' => null, 'is_admin' => false])->save();
        config(['loveuno.beta_invite_only' => true]);
        $this->viaForm(['tbt' => $this->token()]);
        $this->assertGuest();
    }

    public function test_unbound_goes_to_bind_page_and_binds_after_confirmed_login(): void
    {
        Notification::fake();
        $u = $this->member('love@example.com');
        $this->viaForm(['tbt' => $this->token(['e' => 'tb-mail@example.com'])])->assertRedirect(route('taiwanbible.bind'));
        $this->assertGuest();
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->assertArrayNotHasKey('e', session(TaiwanBibleLogin::SESSION_KEY)); // 台灣聖經網的信箱不存
        $this->get(route('taiwanbible.bind'))->assertOk()->assertSee('tbUser')->assertSee($k)
            ->assertDontSee('tb-mail@example.com', false) // 小布審 ①：Email 不預填
            ->assertSee('value="1">', false)->assertDontSee('value="1" checked', false) // 確認框預設不勾
            ->assertSee('只有 tbUser 是您自己的台灣聖經網帳號才勾')
            ->assertSee('不是台灣聖經網的密碼');
        Notification::assertNothingSent();

        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertRedirect(route('home'))->assertSessionHas('status', '已綁定台灣聖經網帳號，下次從台灣聖經網連過來會直接登入。確認信已寄到您的愛諾園信箱。');
        $this->assertSame($u->id, (int) DB::table('taiwanbible_links')->where('u', 'tbUser')->value('user_id'));
        // 綁定成功寄到愛諾園信箱（不是 token 裡的信箱），信裡有解除方式
        Notification::assertSentOnDemand(TaiwanBibleLinked::class, function ($n, $ch, AnonymousNotifiable $to) {
            $mail = $n->toMail($to);

            return $to->routes['mail'] === 'love@example.com' && str_contains(implode("\n", $mail->introLines), '解除綁定')
                && str_contains(implode("\n", $mail->introLines), 'tbUser');
        });
        Notification::assertSentOnDemandTimes(TaiwanBibleLinked::class, 1);

        auth()->logout();
        $this->flushSession();
        $this->viaForm(['tbt' => $this->token()]);
        $this->assertAuthenticatedAs($u);
    }

    public function test_wrong_password_on_bind_page_keeps_pending(): void
    {
        $u = $this->member();
        $this->viaForm(['tbt' => $this->token()]);
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->from(route('taiwanbible.bind'))->post(route('login.store'), ['email' => $u->email, 'password' => 'nope-nope-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertRedirect(route('taiwanbible.bind'));
        $this->assertGuest();
        $this->assertNotNull(session(TaiwanBibleLogin::SESSION_KEY));
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_plain_login_or_unconfirmed_or_wrong_k_does_not_bind(): void
    {
        $u = $this->member();
        foreach ([[], ['tbt_k' => 'KEEP'], ['tbt_k' => str_repeat('0', 32), 'tbt_confirm' => '1']] as $extra) {
            $this->viaForm(['tbt' => $this->token()]);
            if (($extra['tbt_k'] ?? null) === 'KEEP') {
                $extra['tbt_k'] = session(TaiwanBibleLogin::SESSION_KEY)['k']; // 對的 k 但沒勾確認
            }
            $this->post(route('login.store'), array_merge(['email' => $u->email, 'password' => 'secret-pass-1'], $extra));
            $this->assertAuthenticatedAs($u);
            $this->assertNull(session(TaiwanBibleLogin::SESSION_KEY));
            auth()->logout();
            $this->flushSession();
        }
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_pending_expires(): void
    {
        $u = $this->member();
        $this->viaForm(['tbt' => $this->token()]);
        $p = session(TaiwanBibleLogin::SESSION_KEY);
        session()->put(TaiwanBibleLogin::SESSION_KEY, array_merge($p, ['exp' => time() - 1]));
        $this->get(route('taiwanbible.bind'))->assertRedirect(route('home'));
        $this->viaForm(['tbt' => $this->token()]);
        $p = session(TaiwanBibleLogin::SESSION_KEY);
        session()->put(TaiwanBibleLogin::SESSION_KEY, array_merge($p, ['exp' => time() - 1]));
        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $p['k'], 'tbt_confirm' => '1'])
            ->assertSessionHas('status', '台灣聖經網帳號綁定已逾時，沒有綁定；請從台灣聖經網重新連過來。');
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_user_already_bound_to_another_tb_account(): void
    {
        $u = $this->member();
        $this->link($u, 'oldTb');
        $this->viaForm(['tbt' => $this->token()]);
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertSessionHas('status', '您的愛諾園帳號已經綁定另一個台灣聖經網帳號，這次沒有綁定；要換的話請先到「帳號管理」解除綁定。');
        $this->assertSame(1, DB::table('taiwanbible_links')->count());
    }

    public function test_tb_account_bound_between_pending_and_login(): void
    {
        $u = $this->member();
        $other = $this->member('o@example.com');
        $this->viaForm(['tbt' => $this->token()]);
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->link($other); // 中間被別人綁走
        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertSessionHas('status', '這個台灣聖經網帳號已經綁定另一個愛諾園帳號，這次沒有綁定。如有問題請與我們聯絡。');
        $this->assertSame($other->id, (int) DB::table('taiwanbible_links')->where('u', 'tbUser')->value('user_id'));
    }

    public function test_u_is_case_sensitive(): void
    {
        $u = $this->member();
        $this->link($u, 'TBUSER');
        $this->viaForm(['tbt' => $this->token()])->assertRedirect(route('taiwanbible.bind'));
        $this->assertGuest();
    }

    public function test_logged_in_other_account_is_not_logged_out_and_told_to_logout(): void
    {
        $other = $this->member('o@example.com');
        $other->forceFill(['name' => '別的會員'])->save();
        $this->actingAs($other);
        $this->get('/?tbt=' . $this->token())->assertRedirect(route('taiwanbible.bind'));
        $this->assertAuthenticatedAs($other); // 小布審 ③：不登出
        $this->get(route('taiwanbible.bind'))->assertOk()->assertSee('您目前登入的是愛諾園帳號')->assertSee('別的會員')
            ->assertSee('請先登出')->assertSee(route('logout'), false)->assertDontSee('name="tbt_k"', false);
        $this->assertAuthenticatedAs($other);
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_bind_page_no_account_copy_follows_registration_switch(): void
    {
        $this->viaForm(['tbt' => $this->token()]);
        config(['loveuno.registration_open' => true]);
        $this->get(route('taiwanbible.bind'))->assertOk()->assertSee('還沒有愛諾園帳號？')->assertSee(route('register'), false)
            ->assertSee('回台灣聖經網再點一次');
        config(['loveuno.registration_open' => false, 'loveuno.contact_email' => 'help@example.com']);
        $this->get(route('taiwanbible.bind'))->assertOk()->assertSee('目前沒有開放註冊')->assertSee('help@example.com')
            ->assertDontSee(route('register'), false);
    }

    // Asana 1221707469845351：舊站綁定頁上線新說明後，真實訪客進來仍然 0 次互動就離開（12/25、12/26），
    // 最可能是沒有愛諾園帳號；「沒帳號」的出路要放在表單前面，手機第一屏就看得到，不用捲過整個登入表單。
    public function test_bind_page_shows_no_account_path_before_login_form(): void
    {
        $this->viaForm(['tbt' => $this->token()]);
        foreach ([true, false] as $open) {
            config(['loveuno.registration_open' => $open, 'loveuno.contact_email' => 'help@example.com']);
            $html = $this->get(route('taiwanbible.bind'))->assertOk()->getContent();
            $noAcct = mb_strpos($html, '還沒有愛諾園帳號？');
            $form = mb_strpos($html, 'name="tbt_k"');
            $this->assertNotFalse($noAcct);
            $this->assertNotFalse($form);
            $this->assertLessThan($form, $noAcct, '沒帳號的出路要在登入表單前面');
            $this->assertSame(1, mb_substr_count($html, '還沒有愛諾園帳號？'), '只出現一次，不要上下重複');
            // 區塊有標題可給讀屏軟體跳：section aria-labelledby 指向 h2
            $this->assertMatchesRegularExpression('/<section[^>]*aria-labelledby="tbt-no-account"/', $html);
            $this->assertMatchesRegularExpression('/<h2[^>]*id="tbt-no-account"[^>]*>還沒有愛諾園帳號？<\/h2>/u', $html);
            // 有帳號的人也要知道表單是給誰的
            $this->assertMatchesRegularExpression('/<h2[^>]*id="tbt-have-account"[^>]*>已經有愛諾園帳號<\/h2>/u', $html);
        }
    }

    public function test_admin_cannot_log_in_or_bind_via_taiwanbible(): void
    {
        // 小布審 ⑤ 保守預設：管理員排除（待熊叔叔確認）
        $admin = $this->member();
        $admin->forceFill(['is_admin' => true])->save();
        $this->link($admin);
        $this->viaForm(['tbt' => $this->token()]);
        $this->assertGuest();

        DB::table('taiwanbible_links')->delete();
        $this->viaForm(['tbt' => $this->token()]);
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1']);
        $this->assertAuthenticatedAs($admin); // 一般登入照常
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_login_sets_script(): void
    {
        // 小雙審 ②：跟 LoginController::store 一樣記顯示語言
        $u = $this->member();
        $u->forceFill(['script' => 'hans'])->save();
        $this->link($u);
        $this->viaForm(['tbt' => $this->token()])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
        $this->assertSame('hans', session('script'));
    }

    public function test_signed_in_other_user_is_not_switched(): void
    {
        // 小布複審 73f3ed2 第 1 點：登入 A、token 綁的是 B → 還是 A、看到提示、session 不動、remember_token 不變
        $b = $this->member('b@example.com');
        $this->link($b);
        $a = $this->member('a@example.com');
        $a->forceFill(['name' => '會員甲', 'remember_token' => 'remember-A-token'])->save();
        $this->actingAs($a)->withSession(['other_stuff' => 'keep-me']);
        foreach (['post' => fn () => $this->viaForm(['tbt' => $this->token()]), 'get' => fn () => $this->get('/?tbt=' . $this->token())] as $how => $send) {
            $send()->assertOk()->assertSee('綁定的是另一個愛諾園帳號')->assertSee('會員甲')->assertSee('要切換的話，請先登出')
                ->assertSee(route('logout'), false)->assertDontSee('b@example.com');
            $this->assertAuthenticatedAs($a);
            $this->assertSame('keep-me', session('other_stuff'), $how); // invalidate 會清掉
        }
        $this->assertSame('remember-A-token', $a->fresh()->remember_token);
        $this->assertNull(DB::table('taiwanbible_links')->where('u', 'tbUser')->value('last_login_at')); // 沒登入就不記
    }

    public function test_signed_in_same_user_just_goes_home(): void
    {
        $u = $this->member();
        $this->link($u);
        $this->actingAs($u)->viaForm(['tbt' => $this->token()])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
    }

    public function test_linked_mail_escapes_markdown_in_u(): void
    {
        // 小布複審 73f3ed2 第 2 點：信件每行走 Markdown，u 不能變成連結
        $u = $this->member();
        $evil = '[點這裡](https://evil.example/x)';
        $html = (string) (new TaiwanBibleLinked('會員', $evil))->toMail($u)->render();
        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringContainsString('[點這裡](https://evil.example/x)', html_entity_decode($html));
        $this->assertStringContainsString('href="' . route('center.account'), $html); // 正常的按鈕還在
    }

    public function test_beta_readonly_does_not_write_link(): void
    {
        // 小雙審 ③：唯讀時解除綁定被擋，綁定也不能寫
        $u = $this->member();
        $this->viaForm(['tbt' => $this->token()]);
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        config(['loveuno.beta_readonly' => true]);
        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertSessionHas('status', \App\Http\Middleware\BetaReadonly::MESSAGE);
        $this->assertAuthenticatedAs($u);
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_get_entry_shares_tbt_entry_throttle_with_post(): void
    {
        $u = $this->member();
        $this->link($u);
        for ($i = 0; $i < 30; $i++) {
            $this->viaForm(['tbt' => 'x.y'])->assertRedirect(route('home'));
        }
        $this->get('/?tbt=' . $this->token())->assertStatus(429); // 同一個 tbt-entry 計數
        $this->assertGuest();
        $this->get('/')->assertOk(); // 沒帶 tbt 的首頁不受影響
    }

    public function test_head_does_not_consume_token(): void
    {
        $u = $this->member();
        $this->link($u);
        $tok = $this->token();
        $this->call('HEAD', '/?tbt=' . $tok)->assertRedirect(route('home'));
        $this->call('HEAD', '/auth/taiwanbible?tbt=' . $tok)->assertRedirect(route('home'));
        $this->assertGuest();
        $this->assertSame(0, DB::table('taiwanbible_nonces')->count());
        $this->get('/?tbt=' . $tok)->assertRedirect(route('home')); // 之後真的點進來還能用
        $this->assertAuthenticatedAs($u);
    }

    public function test_tables_checked_only_after_signature(): void
    {
        Schema::drop('taiwanbible_nonces');
        Log::spy();
        $this->viaForm(['tbt' => $this->token([], random_bytes(32))]);
        Log::shouldHaveReceived('info')->with('[tbt] reject_sig')->once();
        Log::shouldNotHaveReceived('info', ['[tbt] disabled_no_table']);
        $this->viaForm(['tbt' => $this->token()]);
        Log::shouldHaveReceived('info')->with('[tbt] disabled_no_table')->once();
        $this->assertGuest();
    }

    public function test_account_page_shows_link_and_unlink(): void
    {
        $u = $this->member();
        $this->actingAs($u)->get(route('center.account'))->assertOk()->assertDontSee('解除綁定');
        $this->link($u);
        $this->actingAs($u)->get(route('center.account'))->assertOk()->assertSee('tbUser')->assertSee('解除綁定');
        $this->actingAs($u)->post(route('taiwanbible.unlink'))->assertRedirect(route('center.account'))
            ->assertSessionHas('status', '已解除台灣聖經網帳號綁定。');
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_unlink_needs_login(): void
    {
        $this->post(route('taiwanbible.unlink'))->assertRedirect(route('login'));
    }

    public function test_bind_page_without_pending_goes_home(): void
    {
        $this->get(route('taiwanbible.bind'))->assertRedirect(route('home'));
    }

    public function test_account_deleter_removes_link(): void
    {
        // 小布審 ④：註銷只清資料、帳號列留著，外鍵 cascade 不會動，要 AccountDeleter 自己刪
        Notification::fake();
        $u = $this->member();
        $keep = $this->member('k@example.com');
        $this->link($u);
        $this->link($keep, 'keepTb');
        $this->assertTrue(AccountDeleter::delete($u, '測試註銷', $u));
        $this->assertSame(0, DB::table('taiwanbible_links')->where('user_id', $u->id)->count());
        $this->assertSame(1, DB::table('taiwanbible_links')->where('user_id', $keep->id)->count());
        $this->assertNotNull(DB::table('users')->where('id', $u->id)->value('deleted_at'));
        $this->viaForm(['tbt' => $this->token()])->assertRedirect(route('taiwanbible.bind')); // 之後同一個 u 變回未綁定
        $this->assertGuest();
    }

    public function test_deleting_user_removes_link(): void
    {
        $u = $this->member();
        $this->link($u);
        DB::table('users')->where('id', $u->id)->delete();
        $this->assertSame(0, DB::table('taiwanbible_links')->count());
    }

    public function test_plain_home_unaffected(): void
    {
        $this->get('/')->assertOk();
    }
}
