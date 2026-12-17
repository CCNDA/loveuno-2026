<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\LoveStory;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NewsLoveStoryTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender, array $over = []): User
    {
        $u = User::factory()->create(['name' => $name] + $over);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990]);

        return $u;
    }

    public function test_admin_manages_announcements_and_guests_read_them(): void
    {
        $admin = $this->member('管理員', '女', ['is_admin' => true]);
        $u = $this->member('會員', '女');
        $this->actingAs($u)->get('/admin/news')->assertForbidden();

        $this->actingAs($admin)->get('/admin/news/new')->assertOk();
        $this->actingAs($admin)->post('/admin/news', ['title' => '系統維護', 'body' => "週一凌晨維護\n造成不便敬請見諒", 'publish' => 'now'])->assertRedirect('/admin/news');
        $this->actingAs($admin)->post('/admin/news', ['title' => '草稿公告', 'body' => '還沒好', 'publish' => 'draft'])->assertRedirect();
        $this->actingAs($admin)->post('/admin/news', ['title' => '預定公告', 'body' => '明天', 'publish' => 'at'])->assertSessionHasErrors('published_at');
        $this->actingAs($admin)->post('/admin/news', ['title' => '預定公告', 'body' => '明天', 'publish' => 'at', 'published_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertRedirect();
        [$pub, $draft, $later] = Announcement::orderBy('id')->get()->all();

        auth()->logout();
        $this->flushSession(); // 剛剛「存好了」的提示裡有標題
        $this->get('/news')->assertOk()->assertSee('系統維護')->assertDontSee('草稿公告')->assertDontSee('預定公告');
        $this->get("/news/{$pub->id}")->assertOk()->assertSee('週一凌晨維護<br />', false);
        $this->get("/news/{$draft->id}")->assertNotFound();
        $this->get("/news/{$later->id}")->assertNotFound();
        $this->actingAs($admin)->get("/news/{$draft->id}")->assertOk()->assertSee('還沒發佈');

        $this->actingAs($admin)->put("/admin/news/{$draft->id}", ['title' => '草稿改好了', 'body' => '好了', 'publish' => 'now'])->assertRedirect('/admin/news');
        $this->assertTrue($draft->fresh()->isPublished());
        $this->actingAs($admin)->delete("/admin/news/{$pub->id}")->assertRedirect('/admin/news');
        $this->assertNull(Announcement::find($pub->id));
        $this->get('/')->assertSee(route('news.index'), false); // 頁尾
    }

    public function test_submit_review_and_show_love_story(): void
    {
        Storage::fake('avatars');
        $he = $this->member('弟兄', '男');
        $she = $this->member('姊妹', '女');
        $other = $this->member('路人', '女');
        $admin = $this->member('管理員', '男', ['is_admin' => true]);

        $this->get('/love-stories/new')->assertRedirect('/login');
        $this->actingAs($she)->get('/love-stories/new')->assertOk()->assertSee('value="' . $she->id . '"', false);
        $form = ['title' => '神所配合的', 'male_id' => $he->id, 'female_id' => $she->id, 'body' => "我們在愛諾園認識。\n感謝主！"];
        // 性別不對、不是本人
        $this->actingAs($she)->post('/love-stories', ['male_id' => $other->id] + $form)->assertSessionHasErrors(['male_id' => '這個會員編號不對，請再跟對方確認一次。']);
        $this->actingAs($she)->post('/love-stories', ['male_id' => 999999] + $form)->assertSessionHasErrors(['male_id' => '這個會員編號不對，請再跟對方確認一次。']);
        $this->actingAs($other)->post('/love-stories', $form)->assertSessionHasErrors(['male_id' => '請用男方或女方本人的帳號投稿（您的會員編號是 ' . $other->id . '）。']);
        $this->assertSame(0, LoveStory::count());

        $this->actingAs($she)->post('/love-stories', $form + ['photo' => UploadedFile::fake()->image('us.jpg', 1600, 1200)])->assertRedirect();
        $s = LoveStory::sole();
        $this->assertSame('pending', $s->status);
        Storage::disk('avatars')->assertExists($s->photo_path);

        // 審核中：投稿的人、管理員看得到；別人、訪客看不到
        $this->actingAs($she)->get("/love-stories/{$s->id}")->assertOk()->assertSee('審核中');
        $this->actingAs($other)->get("/love-stories/{$s->id}")->assertNotFound();
        $this->actingAs($other)->get("/love-stories/{$s->id}/photo")->assertNotFound();
        $this->actingAs($admin)->get('/admin/love-stories')->assertOk()->assertSee('神所配合的');
        $this->actingAs($she)->post("/admin/love-stories/{$s->id}", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($admin)->post("/admin/love-stories/{$s->id}", ['decision' => 'approve'])->assertRedirect('/admin/love-stories');

        auth()->logout();
        $this->get('/love-stories')->assertOk()->assertSee('神所配合的');
        $this->get("/love-stories/{$s->id}")->assertOk()->assertDontSee(route('members.show', $he), false)->assertSee('後可以看到兩位的檔案')->assertSee('感謝主', false);
        $this->actingAs($other)->get("/love-stories/{$s->id}")->assertSee('弟兄')->assertSee('姊妹');
        auth()->logout();
        $this->get("/love-stories/{$s->id}/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        // 單篇頁照片點了同頁放大看整張（熊叔叔 12/8）
        $this->get("/love-stories/{$s->id}")->assertSee('class="story-photo"', false)->assertSee('data-zoom>', false)->assertSee('點了放大看整張');
        // 列表照片維持裁切、點了同頁看完整原圖（12/8 公測會議）；沒登入也要載 zoom.js
        $list = $this->get('/love-stories')->getContent();
        $this->assertStringContainsString('<a class="story-img-link" href="' . route('love-stories.photo', $s) . '" data-zoom-href aria-label="放大看「', $list);
        $this->assertStringContainsString('js/zoom.js', $list);
        $this->assertStringContainsString('js/zoom.js', $this->get("/love-stories/{$s->id}")->getContent());
        // 回清單的連結有返回圖示、不是只有文字（熊叔叔 12/15 TG）
        $this->assertMatchesRegularExpression('#<a class="back-link" href="' . preg_quote(route('love-stories.index'), '#') . '">\\s*<svg class="icon"[^>]*>.*?</svg>\\s*<span>回愛的見證</span></a>#s', $this->get("/love-stories/{$s->id}")->getContent());
        $this->get('/')->assertSee('愛的見證')->assertSee(route('love-stories.show', $s), false)->assertSee('閱讀完整內容')->assertSee(route('love-stories.index'), false)->assertSee('更多愛的故事')->assertDontSee('閱讀這則見證');

        // 撤下：照片刪掉、不公開
        $path = $s->photo_path;
        $this->actingAs($admin)->post("/admin/love-stories/{$s->id}", ['decision' => 'reject'])->assertRedirect();
        Storage::disk('avatars')->assertMissing($path);
        auth()->logout();
        $this->get("/love-stories/{$s->id}")->assertNotFound();
        $this->get('/')->assertDontSee('閱讀完整內容')->assertDontSee('更多愛的故事');
    }

    public function test_welcome_page_follows_design(): void
    {
        $this->get('/')->assertOk()->assertSee('嚴謹認證<br>安心交友', false)->assertSee('基督徒的交友平台')->assertDontSee('我們需要您的支持')->assertSee(e(config('loveuno.links.devote')), false)->assertSee(e(config('loveuno.links.google_review')), false)
            ->assertSee('images/welcome-hero.svg', false)->assertSee('images/feature-3.svg', false); // 熊叔叔 11/5 封面照 Figma Index2
    }

    public function test_legacy_member_number_works(): void
    {
        $he = $this->member('弟兄', '男', ['legacy_id' => 1000014]);
        $she = $this->member('姊妹', '女');
        $this->actingAs($she)->post('/love-stories', ['title' => '舊站認識的', 'male_id' => 1000014, 'female_id' => $she->id, 'body' => '感謝主'])->assertRedirect();
        $this->assertSame($he->id, LoveStory::sole()->male_id);
    }

    // 11/22 起新版編號沿用舊站、之後新註冊的也是 7 位數：7 位數的新版編號要找得到本人
    public function test_seven_digit_new_site_number_works(): void
    {
        $he = $this->member('弟兄', '男');
        \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=0');
        \Illuminate\Support\Facades\DB::table('users')->where('id', $he->id)->update(['id' => 1020001]);
        \Illuminate\Support\Facades\DB::table('profiles')->where('user_id', $he->id)->update(['user_id' => 1020001]);
        \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=1');
        $she = $this->member('姊妹', '女');
        $this->actingAs($she)->post('/love-stories', ['title' => '新版認識的', 'male_id' => 1020001, 'female_id' => $she->id, 'body' => '感謝主'])->assertRedirect();
        $this->assertSame(1020001, (int) LoveStory::sole()->male_id);
    }

    // 照片焦點（熊叔叔 2026-11-05「愛的見證照片是否可以判斷臉，而不是被切掉」）
    public function test_admin_sets_photo_focus_and_pages_use_it(): void
    {
        $admin = $this->member('管理員', '女', ['is_admin' => true]);
        $s = new LoveStory;
        $s->forceFill(['title' => '焦點測試', 'body' => '內容', 'status' => 'approved', 'approved_at' => now(), 'photo_path' => 'love/x.jpg'])->save();
        $this->get('/love-stories')->assertSee('object-position: 50% 30%', false); // 沒設：上方
        $this->actingAs($admin)->post(route('admin.love-stories.focus', $s), ['x' => 61, 'y' => 53])->assertRedirect();
        auth()->logout(); // 封面頁是沒登入的人看的
        $this->get('/love-stories')->assertSee('object-position: 61% 53%', false);
        $this->get('/')->assertSee('object-position: 61% 53%', false);
        $this->actingAs($admin)->post(route('admin.love-stories.focus', $s), ['x' => 150, 'y' => 0])->assertSessionHasErrors('x');
        $member = $this->member('一般', '男');
        $this->actingAs($member)->post(route('admin.love-stories.focus', $s), ['x' => 1, 'y' => 1])->assertForbidden();
    }

    // 自動找臉：主機沒裝（路徑不存在）時不出錯、焦點留空用預設
    public function test_face_focus_missing_tool_returns_null(): void
    {
        config(['loveuno.face.python' => '/nonexistent/python', 'loveuno.face.script' => '/nonexistent/face_focus.py']);
        $this->assertNull(\App\Support\FaceFocus::find(__FILE__));
    }

    public function test_approved_love_story_outputs_og_meta_tags(): void
    {
        Storage::fake('avatars');
        $he = $this->member('弟兄', '男');
        $she = $this->member('姊妹', '女');

        $makeStory = function (array $attrs) use ($he, $she): LoveStory {
            $s = new LoveStory;
            $s->forceFill(array_merge([
                'submitter_id' => $she->id,
                'male_id' => $he->id,
                'female_id' => $she->id,
            ], $attrs))->save();

            return $s;
        };

        $pending = $makeStory([
            'title' => '草稿見證',
            'body' => '尚未公開的見證內容。',
            'status' => 'pending',
        ]);
        // 未公開見證（投稿者預覽）不輸出文章 OG 標籤
        $this->actingAs($she)->get("/love-stories/{$pending->id}")
            ->assertOk()
            ->assertDontSee('property="og:image"', false);

        auth()->logout();
        $withPhoto = $makeStory([
            'title' => '「真愛」見證 <感謝主>',
            'body' => "第一行\n\n第二行與「主的恩典」",
            'photo_path' => 'love/sample.jpg',
            'status' => 'approved',
        ]);
        $this->get("/love-stories/{$withPhoto->id}")
            ->assertOk()
            ->assertSee('<meta property="og:title" content="「真愛」見證 &lt;感謝主&gt;｜愛的見證｜愛諾園">', false)
            ->assertSee('<meta property="og:type" content="article">', false)
            ->assertSee('<meta property="og:url" content="' . route('love-stories.show', $withPhoto) . '">', false)
            ->assertSee('<meta property="og:site_name" content="愛諾園">', false)
            ->assertSee('<meta property="og:description" content="第一行 第二行與「主的恩典」">', false)
            ->assertSee('<meta property="og:image" content="' . route('love-stories.photo', $withPhoto) . '">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false);

        $noPhoto = $makeStory([
            'title' => '無照片見證',
            'body' => '文字見證內容。',
            'photo_path' => null,
            'status' => 'approved',
        ]);
        $this->get("/love-stories/{$noPhoto->id}")
            ->assertOk()
            ->assertSee('<meta property="og:image" content="' . asset('images/app/icon-512.png') . '">', false)
            ->assertSee('<meta name="twitter:card" content="summary">', false);
    }
}
