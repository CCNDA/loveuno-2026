<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
    }

    private function member(string $name = '會員', bool $admin = false): User
    {
        $u = User::factory()->create(['name' => $name]);
        $u->forceFill(['is_admin' => $admin])->save();
        Profile::create(['user_id' => $u->id, 'gender' => '女']);

        return $u->fresh();
    }

    public function test_guest_cannot_upload_or_view(): void
    {
        $u = $this->member();
        $this->get('/me/photo')->assertRedirect('/login');
        $this->get("/photos/{$u->id}")->assertRedirect('/login');
    }

    public function test_upload_is_reencoded_and_pending(): void
    {
        $u = $this->member();
        $file = UploadedFile::fake()->image('me.png', 800, 600);

        $this->actingAs($u)->post('/me/photo', ['photo' => $file])->assertRedirect(route('profile.edit') . '#photo-title');

        $p = $u->profile->fresh();
        $this->assertSame('pending', $p->photo_review_status);
        $this->assertNull($p->photo_path);
        Storage::disk('avatars')->assertExists($p->photo_review_path);
        $info = getimagesizefromstring(Storage::disk('avatars')->get($p->photo_review_path));
        $this->assertSame([600, 600, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]); // 一律重做成 600×600 JPEG
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.jpg$/', $p->photo_review_path); // 亂數檔名，不沿用原檔名
        $this->assertStringNotContainsString('Exif', substr(Storage::disk('avatars')->get($p->photo_review_path), 0, 200)); // 重做的 JPEG 沒有 EXIF 區段
    }

    public function test_fake_image_and_small_image_are_rejected(): void
    {
        $u = $this->member();
        $fake = UploadedFile::fake()->createWithContent('evil.jpg', '<?php echo 1;');
        $this->actingAs($u)->post('/me/photo', ['photo' => $fake])->assertSessionHasErrors('photo', null, 'photo');
        $small = UploadedFile::fake()->image('tiny.jpg', 100, 100);
        $this->actingAs($u)->post('/me/photo', ['photo' => $small])->assertSessionHasErrors('photo', null, 'photo');
        $big = UploadedFile::fake()->image('big.jpg', 800, 800)->size(6000);
        $this->actingAs($u)->post('/me/photo', ['photo' => $big])->assertSessionHasErrors('photo', null, 'photo');
        $this->assertNull($u->profile->fresh()->photo_path);
    }

    private function upload(User $u, string $name = 'a.jpg'): string
    {
        $this->actingAs($u)->post('/me/photo', ['photo' => UploadedFile::fake()->image($name, 400, 400)])->assertSessionHasNoErrors();

        return $u->profile->fresh()->photo_review_path;
    }

    private function decide(User $admin, User $u, string $photo, string $decision, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($admin)->from('/admin/photos')->post("/admin/photos/{$u->id}", ['decision' => $decision, 'photo' => $photo] + $more);
    }

    // 熊叔叔 2027-01-02 TG「頭像未通過不應該顯示，不通過的時候保留原狀，舊頭像或是文字」
    public function test_photo_in_review_is_not_shown_on_site_even_to_owner_and_admin(): void
    {
        $owner = $this->member('本人');
        $other = $this->member('別人');
        $admin = $this->member('管理員', true);
        $this->upload($owner);

        foreach ([$owner, $admin, $other] as $who) {
            $this->actingAs($who)->get("/photos/{$owner->id}")->assertNotFound();
            $this->assertStringNotContainsString('<img', view('partials.avatar', ['user' => $owner->fresh()])->render(), $who->name . '看到的還是文字頭像');
        }
        // 送審的那張：本人在設定頁、管理員在審核頁看得到，別人看不到
        foreach ([$owner, $admin] as $who) {
            $this->actingAs($who)->get("/photos/{$owner->id}/review")->assertOk()->assertHeader('Content-Type', 'image/jpeg')
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->actingAs($other)->get("/photos/{$owner->id}/review")->assertNotFound();
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertSee("/photos/{$owner->id}/review", false)
            ->assertSee('這張正在審核中')->assertSee('看到的都是名字的第一個字');
        $this->actingAs($other)->get(route('members.show', $owner))->assertDontSee('/review', false);
        auth()->logout();
        $this->get("/photos/{$owner->id}/review")->assertRedirect('/login');
    }

    public function test_old_photo_stays_until_new_one_is_approved(): void
    {
        $owner = $this->member('本人');
        $other = $this->member('別人');
        $admin = $this->member('管理員', true);
        $first = $this->upload($owner);

        $this->actingAs($other)->get('/admin/photos')->assertForbidden();
        $this->decide($other, $owner, $first, 'approve')->assertForbidden();
        auth()->logout();
        $this->get('/admin/photos')->assertRedirect('/login');

        $this->actingAs($admin)->get('/admin/photos')->assertOk()->assertSee('本人')->assertSee("/photos/{$owner->id}/review", false);
        $this->decide($admin, $owner, $first, 'approve')->assertRedirect('/admin/photos');
        $p = $owner->profile->fresh();
        $this->assertSame([$first, 'approved', null, ''], [$p->photo_path, $p->photo_status, $p->photo_review_path, $p->photo_review_status]);
        Storage::disk('avatars')->assertExists($first);
        $this->actingAs($other)->get("/photos/{$owner->id}")->assertOk();
        $other->profile->forceFill(['pref_gender' => '女'])->save(); // 沒設交友條件不列人（11/4）
        $this->actingAs($other)->get('/members')->assertSee("/photos/{$owner->id}", false);

        // 換第二張：審核前大家看到的還是第一張
        $second = $this->upload($owner, 'b.jpg');
        $this->assertNotSame($first, $second);
        Storage::disk('avatars')->assertExists([$first, $second]);
        $bytes = Storage::disk('avatars')->get($first);
        foreach ([$owner, $other, $admin] as $who) {
            $this->assertSame($bytes, $this->actingAs($who)->get("/photos/{$owner->id}")->assertOk()->getContent());
        }
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertSee('看到的都是原本的照片');

        // 通過了才換、才刪第一張
        $this->decide($admin, $owner, $second, 'approve');
        $this->assertSame($second, $owner->profile->fresh()->photo_path);
        Storage::disk('avatars')->assertMissing($first)->assertExists($second);
    }

    public function test_reject_keeps_the_old_photo_and_tells_the_owner_why(): void
    {
        $owner = $this->member('本人');
        $other = $this->member('別人');
        $admin = $this->member('管理員', true);
        $first = $this->upload($owner);
        $this->decide($admin, $owner, $first, 'approve');
        $second = $this->upload($owner, 'b.jpg');

        // 沒選理由、理由不在清單：擋下來，什麼都不變
        foreach ([[], ['reason' => ''], ['reason' => '隨便寫']] as $bad) {
            $this->decide($admin, $owner, $second, 'reject', $bad)->assertSessionHasErrors('reason', null, 'p' . $owner->id);
            $this->assertSame('pending', $owner->profile->fresh()->photo_review_status);
            Storage::disk('avatars')->assertExists($second);
        }
        $this->actingAs($admin)->followingRedirects()->from('/admin/photos')->post("/admin/photos/{$owner->id}", ['decision' => 'reject', 'photo' => $second])
            ->assertSee('不通過要選一個理由（會員看得到）。');

        $this->decide($admin, $owner, $second, 'reject', ['reason' => '看不到本人的臉'])->assertSessionHas('status');
        $p = $owner->profile->fresh();
        $this->assertSame([$first, 'approved', null, 'rejected', '看不到本人的臉'],
            [$p->photo_path, $p->photo_status, $p->photo_review_path, $p->photo_review_status, $p->photo_review_reason]);
        Storage::disk('avatars')->assertMissing($second)->assertExists($first);
        $this->actingAs($other)->get("/photos/{$owner->id}")->assertOk();
        $this->actingAs($owner)->get("/photos/{$owner->id}/review")->assertNotFound();
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertSee('原因：看不到本人的臉。原本的照片沒有變。請換一張再上傳。');
        $this->actingAs($other)->get(route('members.show', $owner))->assertDontSee('看不到本人的臉');

        // 重新上傳：舊的理由不再顯示
        $this->upload($owner, 'c.jpg');
        $this->assertSame('', $owner->profile->fresh()->photo_review_reason);
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertDontSee('沒有通過審核');
    }

    public function test_reject_without_old_photo_goes_back_to_the_letter_and_old_rows_without_reason_are_fine(): void
    {
        $owner = $this->member('本人');
        $admin = $this->member('管理員', true);
        $path = $this->upload($owner);
        $this->decide($admin, $owner, $path, 'reject', ['reason' => '照片太模糊或太暗']);
        Storage::disk('avatars')->assertMissing($path);
        $this->assertNull($owner->profile->fresh()->photo_path);
        $this->actingAs($owner)->get("/photos/{$owner->id}")->assertNotFound();
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertSee('原因：照片太模糊或太暗。請換一張再上傳。')->assertDontSee('原本的照片沒有變');

        $owner->profile->fresh()->forceFill(['photo_review_reason' => ''])->save(); // 這版以前的不通過，沒有理由
        $this->actingAs($owner->fresh())->get(route('profile.edit'))->assertOk()->assertSee('上一張大頭照沒有通過審核。請換一張再上傳。');
    }

    public function test_upload_again_cancel_and_delete(): void
    {
        $u = $this->member();
        $admin = $this->member('管理員', true);
        $first = $this->upload($u);
        $second = $this->upload($u, 'b.jpg');
        Storage::disk('avatars')->assertMissing($first)->assertExists($second); // 還沒審就又換一張：只留最新的
        $this->decide($admin, $u, $second, 'approve');

        // 收回送審的：站上那張不變；再按一次不出錯
        $third = $this->upload($u, 'c.jpg');
        $this->actingAs($u)->delete('/me/photo/review')->assertRedirect(route('profile.edit') . '#photo-title')->assertSessionHas('status', '送審的照片收回了。');
        Storage::disk('avatars')->assertMissing($third)->assertExists($second);
        $this->actingAs($u)->delete('/me/photo/review')->assertRedirect()->assertSessionHas('status', '這張照片剛剛審核完了，請看下面的結果。');
        $this->assertSame([$second, ''], [$u->profile->fresh()->photo_path, $u->profile->fresh()->photo_review_status]);

        // 刪掉站上那張：送審中的不動
        $fourth = $this->upload($u, 'd.jpg');
        $this->actingAs($u)->delete('/me/photo')->assertRedirect(route('profile.edit') . '#photo-title');
        Storage::disk('avatars')->assertMissing($second)->assertExists($fourth);
        $this->assertSame([null, 'pending'], [$u->profile->fresh()->photo_path, $u->profile->fresh()->photo_review_status]);
    }

    public function test_decision_does_not_apply_to_a_photo_the_admin_did_not_see(): void
    {
        $owner = $this->member('本人');
        $admin = $this->member('管理員', true);
        foreach (['approve' => [], 'reject' => ['reason' => '不是本人的照片']] as $decision => $more) {
            $seen = $this->upload($owner);           // 管理員打開頁面時看到的
            $now = $this->upload($owner, 'b.jpg');   // 會員又換了一張
            $this->decide($admin, $owner, $seen, $decision, $more)->assertRedirect('/admin/photos')->assertSessionHas('status');
            $p = $owner->profile->fresh();
            $this->assertSame([null, $now, 'pending'], [$p->photo_path, $p->photo_review_path, $p->photo_review_status], $decision);
            Storage::disk('avatars')->assertExists($now);

            $this->actingAs($owner)->delete('/me/photo/review'); // 或是收回了
            $this->decide($admin, $owner, $now, $decision, $more)->assertRedirect('/admin/photos')->assertSessionHas('status');
            $this->assertSame([null, ''], [$owner->profile->fresh()->photo_path, $owner->profile->fresh()->photo_review_status], $decision);
        }
    }

    public function test_member_still_signing_up_can_see_and_take_back_own_photo(): void
    {
        $u = $this->member('還沒開通');
        $u->forceFill(['profile_completed_at' => null])->save();
        $other = $this->member('別人');
        $other->profile->forceFill(['photo_review_path' => 'o.jpg', 'photo_review_status' => 'pending'])->save();
        Storage::disk('avatars')->put('o.jpg', 'x');
        $this->actingAs($u->fresh())->post('/me/photo', ['photo' => UploadedFile::fake()->image('me.jpg', 400, 400)]);
        $this->actingAs($u->fresh())->get("/photos/{$u->id}/review")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertNotSame(200, $this->actingAs($u->fresh())->get("/photos/{$other->id}/review")->getStatusCode());
        $this->actingAs($u->fresh())->delete('/me/photo/review')->assertRedirect(route('profile.edit') . '#photo-title');
        $this->assertSame('', $u->profile->fresh()->photo_review_status);
    }

    public function test_reject_still_works_when_the_file_cannot_be_deleted(): void
    {
        $admin = $this->member('管理員', true);
        $u = $this->member();
        $u->profile->forceFill(['photo_review_path' => 'p.jpg', 'photo_review_status' => 'pending'])->save();
        Storage::shouldReceive('disk')->with('avatars')->andReturn(\Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class, fn ($m) => $m->shouldReceive('delete')->andThrow(new \RuntimeException('R2 down'))));
        Storage::shouldReceive('disk')->andReturn(\Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing());
        \Illuminate\Support\Facades\Log::spy();
        $this->actingAs($admin)->post(route('admin.photos.decide', $u->profile), ['decision' => 'reject', 'photo' => 'p.jpg', 'reason' => '照片太模糊或太暗'])->assertRedirect(route('admin.photos'));
        $this->assertSame('rejected', $u->profile->fresh()->photo_review_status);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->withArgs(fn ($m, $c = []) => ($c['path'] ?? '') === 'p.jpg');
    }

    public function test_account_deletion_removes_the_photo_in_review(): void
    {
        $u = $this->member();
        $path = $this->upload($u);
        \App\Support\AccountDeleter::delete($u->fresh(), '', $u->fresh());
        Storage::disk('avatars')->assertMissing($path);
    }

    // 上線那天：正在等審核的移到送審欄位，沒通過的清掉舊狀態，通過的不動；退版放得回去
    public function test_migration_moves_waiting_photos_and_can_go_back(): void
    {
        $mig = require database_path('migrations/2027_01_02_000001_add_photo_review_to_profiles.php');
        [$wait, $no, $ok, $none] = [$this->member('等'), $this->member('退'), $this->member('過'), $this->member('無')];
        $mig->down();
        $set = fn ($u, $path, $st) => \DB::table('profiles')->where('user_id', $u->id)->update(['photo_path' => $path, 'photo_status' => $st, 'photo_updated_at' => '2027-01-02 01:02:03', 'updated_at' => '2026-12-01 00:00:00']);
        $set($wait, 'w.jpg', 'pending');
        $set($no, null, 'rejected');
        $set($ok, 'o.jpg', 'approved');
        $get = fn ($u, ...$c) => array_values((array) \DB::table('profiles')->where('user_id', $u->id)->first($c));
        $before = \DB::table('profiles')->orderBy('user_id')->get()->all();
        $mig->up();
        $cols = ['photo_path', 'photo_status', 'photo_review_path', 'photo_review_status', 'photo_review_at', 'updated_at'];
        $this->assertSame([null, '', 'w.jpg', 'pending', '2027-01-02 01:02:03', '2026-12-01 00:00:00'], $get($wait, ...$cols));
        $this->assertSame([null, '', null, 'rejected', '2027-01-02 01:02:03', '2026-12-01 00:00:00'], $get($no, ...$cols));
        $this->assertSame(['o.jpg', 'approved', null, '', null, '2026-12-01 00:00:00'], $get($ok, ...$cols));
        $this->assertSame([null, '', null, ''], $get($none, 'photo_path', 'photo_status', 'photo_review_path', 'photo_review_status'));
        $mig->down();
        $this->assertEquals($before, \DB::table('profiles')->orderBy('user_id')->get()->all());
        $mig->up();
    }

    // 等審核的照片如果原檔在舊站公開空間，不能搬進「別人看不到」的欄位：先停下，一筆都不改
    public function test_migration_stops_when_a_waiting_photo_is_still_public(): void
    {
        $mig = require database_path('migrations/2027_01_02_000001_add_photo_review_to_profiles.php');
        $u = $this->member('舊');
        $mig->down();
        try {
            $set = fn ($path, $st) => \DB::table('profiles')->where('user_id', $u->id)->update(['photo_path' => $path, 'photo_status' => $st]);
            foreach (['legacy:member_photo/image/a.jpg', 'lg-' . str_repeat('a', 40) . '.jpg'] as $path) {
                $set($path, 'pending');
                try {
                    $mig->up();
                    $this->fail('應該停下：' . $path);
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString("會員編號 {$u->id}）", $e->getMessage());
                }
                $this->assertFalse(\Schema::hasColumn('profiles', 'photo_review_path'));
                $this->assertSame($path, \DB::table('profiles')->where('user_id', $u->id)->value('photo_path'));
            }
            $set('legacy:member_photo/image/a.jpg', 'approved'); // 審過的照常
        } finally {
            if (! \Schema::hasColumn('profiles', 'photo_review_path')) {
                \DB::table('profiles')->where('photo_status', 'pending')->update(['photo_path' => null, 'photo_status' => '']);
                $mig->up();
            }
        }
        $this->assertSame('approved', $u->profile->fresh()->photo_status);
    }

    public function test_webp_is_accepted_and_huge_images_are_rejected(): void
    {
        $u = $this->member();
        $img = imagecreatetruecolor(300, 300);
        ob_start(); imagewebp($img); $webp = ob_get_clean();
        $this->actingAs($u)->post('/me/photo', ['photo' => UploadedFile::fake()->createWithContent('a.webp', $webp)])
            ->assertSessionHasNoErrors();
        $this->assertSame('pending', $u->profile->fresh()->photo_review_status);

        // 寬或高超過 6000 被驗證擋下（不會真的解開）
        $huge = UploadedFile::fake()->image('huge.png', 6100, 200);
        $this->actingAs($u)->post('/me/photo', ['photo' => $huge])->assertSessionHasErrors('photo', null, 'photo');
        // 像素總數上限在 AvatarImage 裡也有一道
        $this->assertSame(40_000_000, \App\Support\AvatarImage::MAX_PIXELS);
    }

    public function test_review_without_decision_says_so(): void
    {
        $owner = $this->member('本人');
        $admin = $this->member('管理員', true);
        $this->actingAs($owner)->post('/me/photo', ['photo' => UploadedFile::fake()->image('a.jpg', 400, 400)]);
        $p = $owner->profile->fresh();

        $this->actingAs($admin)->from('/admin/photos')->post("/admin/photos/{$p->user_id}", ['photo' => $p->photo_review_path])
            ->assertRedirect('/admin/photos')->assertSessionHasErrors('decision', null, 'p' . $owner->id);
        $this->actingAs($admin)->followingRedirects()->from('/admin/photos')
            ->post("/admin/photos/{$p->user_id}", ['photo' => $p->photo_review_path])
            ->assertSee('請按「通過」或「不通過」');
        $this->assertSame('pending', $p->fresh()->photo_review_status);
    }

    public function test_set_admin_command(): void
    {
        $u = $this->member();
        $this->artisan('user:admin', ['email' => strtoupper($u->email)])->assertSuccessful();
        $this->assertTrue($u->fresh()->is_admin);
        $this->artisan('user:admin', ['email' => $u->email, '--off' => true])->assertSuccessful();
        $this->assertFalse($u->fresh()->is_admin);
        $this->artisan('user:admin', ['email' => 'nobody@example.com'])->assertFailed();
    }

    // 小霏 12/12 補測：自我介紹存檔失敗時，同一頁的大頭照區塊也跳「大頭照沒有上傳成功」（兩個表單共用預設那組錯誤）
    public function test_intro_errors_do_not_show_in_photo_section(): void
    {
        $u = $this->member();
        $this->actingAs($u)->from(route('profile.intro'))
            ->put(route('profile.intro.update'), array_diff_key($this->introForm(), ['hobbies' => 1, 'languages' => 1]))
            ->assertSessionHasErrors(['hobbies', 'languages']);
        // 畫面（跟著轉回自我介紹頁）：大頭照區塊不出現錯誤摘要
        $page = $this->actingAs($u)->followingRedirects()->from(route('profile.intro'))
            ->put(route('profile.intro.update'), array_diff_key($this->introForm(), ['hobbies' => 1]))->assertOk();
        $page->assertDontSee('大頭照沒有上傳成功');
        $page->assertSee('自我介紹還沒存好'); // 自我介紹自己的錯誤摘要還在
    }

    public function test_photo_errors_show_only_in_photo_section(): void
    {
        $u = $this->member();
        $this->actingAs($u)->from(route('profile.edit'))
            ->post('/me/photo', ['photo' => UploadedFile::fake()->create('a.gif', 10, 'image/gif')])
            ->assertSessionHasErrors('photo', null, 'photo')
            ->assertSessionDoesntHaveErrors('photo'); // 預設那組沒有
        // 畫面（跟著轉回個人資料頁）：大頭照區塊顯示錯誤
        $page = $this->actingAs($u)->followingRedirects()->from(route('profile.edit'))
            ->post('/me/photo', ['photo' => UploadedFile::fake()->create('a.gif', 10, 'image/gif')])->assertOk();
        $page->assertSee('大頭照沒有上傳成功');
        $page->assertSee('photo-error', false); // 欄位下面的錯誤也讀得到 photo 那組
        $this->assertSame(1, substr_count($page->getContent(), 'class="error-summary"')); // 只有大頭照那一塊
    }
}
