<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\TaiwanBibleLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_bound_user_logs_in_via_post_root(): void
    {
        $u = $this->member();
        $this->link($u);
        $this->post('/', ['tbt' => $this->token()])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($u);
        $this->assertNotNull(DB::table('taiwanbible_links')->where('u', 'tbUser')->value('last_login_at'));
        $this->assertNotNull($u->fresh()->last_login_at); // Login 事件照常記
    }

    public function test_bound_user_logs_in_via_auth_path_and_get_transition(): void
    {
        $u = $this->member();
        $this->link($u);
        $this->post('/auth/taiwanbible', ['tbt' => $this->token()])->assertRedirect(route('home'));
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
        $this->post('/', ['tbt' => $this->token(['e' => 'other@example.com'])]);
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
        $this->post('/', ['tbt' => $make($this)])->assertRedirect(route('home'));
        $this->assertGuest();
        $this->assertNull(session(TaiwanBibleLogin::SESSION_KEY));
    }

    public function test_replay_is_rejected(): void
    {
        $u = $this->member();
        $this->link($u);
        $tok = $this->token();
        $this->post('/', ['tbt' => $tok]);
        $this->assertAuthenticatedAs($u);
        auth()->logout();
        $this->flushSession();
        $this->post('/', ['tbt' => $tok]);
        $this->assertGuest();
    }

    public function test_feature_off_without_key(): void
    {
        $u = $this->member();
        $this->link($u);
        $tok = $this->token();
        config(['loveuno.taiwanbible_key' => '']);
        $this->post('/', ['tbt' => $tok])->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_suspended_or_deleted_bound_user_not_logged_in(): void
    {
        $u = $this->member();
        $this->link($u);
        $u->forceFill(['suspended_at' => now()])->save();
        $this->post('/', ['tbt' => $this->token()]);
        $this->assertGuest();
        $u->forceFill(['suspended_at' => null, 'deleted_at' => now()])->save();
        $this->post('/', ['tbt' => $this->token()]);
        $this->assertGuest();
    }

    public function test_beta_not_invited_bound_user_not_logged_in(): void
    {
        $u = $this->member();
        $this->link($u);
        $u->forceFill(['beta_invited_at' => null, 'is_admin' => false])->save();
        config(['loveuno.beta_invite_only' => true]);
        $this->post('/', ['tbt' => $this->token()]);
        $this->assertGuest();
    }

    public function test_unbound_goes_to_bind_page_and_binds_after_confirmed_login(): void
    {
        $u = $this->member();
        $this->post('/', ['tbt' => $this->token()])->assertRedirect(route('taiwanbible.bind'));
        $this->assertGuest();
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->get(route('taiwanbible.bind'))->assertOk()->assertSee('tbUser')->assertSee('m@example.com', false)->assertSee($k);

        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertRedirect(route('home'))->assertSessionHas('status', '已綁定台灣聖經網帳號，下次從台灣聖經網連過來會直接登入。');
        $this->assertSame($u->id, (int) DB::table('taiwanbible_links')->where('u', 'tbUser')->value('user_id'));

        auth()->logout();
        $this->flushSession();
        $this->post('/', ['tbt' => $this->token()]);
        $this->assertAuthenticatedAs($u);
    }

    public function test_wrong_password_on_bind_page_keeps_pending(): void
    {
        $u = $this->member();
        $this->post('/', ['tbt' => $this->token()]);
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
            $this->post('/', ['tbt' => $this->token()]);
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
        $this->post('/', ['tbt' => $this->token()]);
        $p = session(TaiwanBibleLogin::SESSION_KEY);
        session()->put(TaiwanBibleLogin::SESSION_KEY, array_merge($p, ['exp' => time() - 1]));
        $this->get(route('taiwanbible.bind'))->assertRedirect(route('home'));
        $this->post('/', ['tbt' => $this->token()]);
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
        $this->post('/', ['tbt' => $this->token()]);
        $k = session(TaiwanBibleLogin::SESSION_KEY)['k'];
        $this->post(route('login.store'), ['email' => $u->email, 'password' => 'secret-pass-1', 'tbt_k' => $k, 'tbt_confirm' => '1'])
            ->assertSessionHas('status', '您的愛諾園帳號已經綁定另一個台灣聖經網帳號，這次沒有綁定；要換的話請先到「帳號管理」解除綁定。');
        $this->assertSame(1, DB::table('taiwanbible_links')->count());
    }

    public function test_tb_account_bound_between_pending_and_login(): void
    {
        $u = $this->member();
        $other = $this->member('o@example.com');
        $this->post('/', ['tbt' => $this->token()]);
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
        $this->post('/', ['tbt' => $this->token()])->assertRedirect(route('taiwanbible.bind'));
        $this->assertGuest();
    }

    public function test_logged_in_other_account_is_logged_out_before_bind(): void
    {
        $other = $this->member('o@example.com');
        $this->actingAs($other);
        $this->post('/', ['tbt' => $this->token()])->assertRedirect(route('taiwanbible.bind'));
        $this->assertGuest();
        $this->assertNotNull(session(TaiwanBibleLogin::SESSION_KEY));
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
