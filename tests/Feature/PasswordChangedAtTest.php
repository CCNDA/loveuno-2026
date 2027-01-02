<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

// users.password_changed_at：會員自己換密碼才記，登入重算雜湊不記（小布 12/24；Asana 1221265817500786）
class PasswordChangedAtTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $plain): User
    {
        $u = User::factory()->create();
        // 舊站匯入的雜湊是強度 10（跟這裡的 BCRYPT_ROUNDS 不同）→ 登入時框架會重算
        DB::table('users')->where('id', $u->id)->update(['password' => password_hash($plain, PASSWORD_BCRYPT, ['cost' => 10])]);

        return $u->fresh();
    }

    public function test_center_password_change_sets_it(): void
    {
        $u = $this->member('old-password-1');
        $this->actingAs($u)->put('/center/password', ['current_password' => 'old-password-1', 'password' => 'new-password-22', 'password_confirmation' => 'new-password-22'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($u->fresh()->password_changed_at);
    }

    public function test_password_reset_sets_it(): void
    {
        $u = $this->member('old-password-1');
        $this->post('/reset-password', ['token' => Password::createToken($u), 'email' => $u->email, 'password' => 'BrandNewPass-31', 'password_confirmation' => 'BrandNewPass-31'])
            ->assertRedirect(route('login'));
        $this->assertNotNull($u->fresh()->password_changed_at);
    }

    public function test_login_rehash_does_not_set_it(): void
    {
        $u = $this->member('old-password-1');
        $this->post('/login', ['email' => $u->email, 'password' => 'old-password-1'])->assertRedirect();
        $this->assertAuthenticatedAs($u);
        $this->assertFalse(str_starts_with((string) DB::table('users')->where('id', $u->id)->value('password'), '$2y$10$'), '登入後雜湊被重算（前提）');
        $this->assertNull($u->fresh()->password_changed_at);
    }
}
