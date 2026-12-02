<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\DiaryDraft;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 寫心情日記／代禱自動存草稿：存主機、每人每種一份、只有本人、只留當天（熊叔叔 2026-12-01；Asana 1221047176231329）
class DiaryDraftTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name = '寫心情日記的人'): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    private function patchDraft(User $u, array $data)
    {
        return $this->actingAs($u)->patchJson(route('diaries.draft.patch'), $data + ['visibility' => 'public', 'is_prayer' => '0', 'draft_token' => 'tokenA1']);
    }

    public function test_autosave_creates_one_draft_per_kind_and_updates_it(): void
    {
        $u = $this->member();

        $this->patchDraft($u, ['title' => '今天', 'body' => ''])->assertOk()->assertJson(['ok' => true, 'draft' => true]);
        $this->patchDraft($u, ['title' => '今天的事', 'body' => '寫到一半'])->assertOk();
        $this->patchDraft($u, ['title' => '請為我禱告', 'body' => '代禱內容', 'is_prayer' => '1', 'draft_token' => 'tokenB2', 'visibility' => 'private'])->assertOk();

        $this->assertSame(2, DiaryDraft::where('user_id', $u->id)->count());
        $d = DiaryDraft::where('user_id', $u->id)->where('kind', 'diary')->first();
        $this->assertSame(['今天的事', '寫到一半', 'public'], [$d->title, $d->body, $d->visibility]);
        $this->assertSame('private', DiaryDraft::where('user_id', $u->id)->where('kind', 'prayer')->value('visibility'));
        $this->assertSame(0, Diary::count(), '草稿不是日記，不會出現在任何日記列表');
    }

    public function test_create_page_brings_back_todays_draft_only_for_owner_and_kind(): void
    {
        $u = $this->member();
        $other = $this->member('別人');
        $this->patchDraft($u, ['title' => '我的草稿標題', 'body' => '我的草稿內文']);

        $html = $this->actingAs($u)->get(route('diaries.create'))->assertOk()->getContent();
        $this->assertStringContainsString('value="我的草稿標題"', $html);
        $this->assertStringContainsString('>我的草稿內文</textarea>', $html);
        $this->assertStringContainsString('已經帶入您今天', $html);
        $this->assertStringContainsString('丟掉草稿', $html);

        $this->actingAs($u)->get(route('diaries.create', ['kind' => 'prayer']))->assertOk()->assertDontSee('我的草稿標題')->assertSee('寫到一半會自動存成草稿');
        $this->actingAs($other)->get(route('diaries.create'))->assertOk()->assertDontSee('我的草稿標題');
        $this->actingAs($other)->get('/')->assertOk()->assertDontSee('我的草稿標題');
        $this->actingAs($u)->get('/')->assertOk()->assertSee('我的草稿標題'); // 首頁對話框的 data-drafts 只有本人的
    }

    public function test_draft_only_lasts_the_day_and_purge_command_removes_old_ones(): void
    {
        $u = $this->member();
        $this->patchDraft($u, ['title' => '昨天的草稿', 'body' => '昨天寫的']);
        DB::table('diary_drafts')->where('user_id', $u->id)->update(['updated_at' => today()->subSecond()]); // 昨天 23:59:59

        $this->actingAs($u)->get(route('diaries.create'))->assertOk()->assertDontSee('昨天的草稿')->assertDontSee('已經帶入您今天');
        $this->actingAs($u)->get('/')->assertOk()->assertDontSee('昨天的草稿');
        $this->assertSame(1, DiaryDraft::count());

        $this->patchDraft($this->member('今天寫的人'), ['title' => '今天的', 'body' => '留著']);
        $this->artisan('diaries:purge-drafts')->assertSuccessful();
        $this->assertSame(['今天的'], DiaryDraft::pluck('title')->all());
    }

    public function test_publishing_clears_the_draft_and_late_autosave_does_not_bring_it_back(): void
    {
        $u = $this->member();
        $this->patchDraft($u, ['title' => '要發佈的', 'body' => '內文內文']);

        $this->actingAs($u)->post(route('diaries.store'), ['title' => '要發佈的', 'body' => '內文內文', 'visibility' => 'public', 'is_prayer' => '0', 'draft_token' => 'tokenA1'])
            ->assertRedirect();
        $this->assertSame(1, Diary::where('user_id', $u->id)->count());
        $this->assertSame(0, DiaryDraft::where('user_id', $u->id)->count());

        // 發佈當下還在路上的最後一次自動存檔晚到：不要又變回草稿
        $this->patchDraft($u, ['title' => '要發佈的', 'body' => '內文內文'])->assertOk()->assertJson(['draft' => false]);
        $this->assertSame(0, DiaryDraft::where('user_id', $u->id)->count());
        // 之後寫新的東西照常存
        $this->patchDraft($u, ['title' => '下一篇', 'body' => ''])->assertJson(['draft' => true]);
        $this->assertSame(1, DiaryDraft::where('user_id', $u->id)->count());
    }

    public function test_publishing_a_prayer_keeps_the_diary_draft(): void
    {
        $u = $this->member();
        $this->patchDraft($u, ['title' => '日記草稿', 'body' => '留著']);
        $this->patchDraft($u, ['title' => '代禱草稿', 'body' => '要發', 'is_prayer' => '1', 'draft_token' => 'tokenB2']);

        $this->actingAs($u)->post(route('diaries.store'), ['title' => '代禱草稿', 'body' => '要發', 'visibility' => 'public', 'is_prayer' => '1', 'draft_token' => 'tokenB2'])->assertRedirect();

        $this->assertSame(['diary'], DiaryDraft::where('user_id', $u->id)->pluck('kind')->all());
    }

    public function test_changing_type_in_the_same_form_moves_the_draft(): void
    {
        $u = $this->member();
        $this->patchDraft($u, ['title' => '本來是日記', 'body' => '內文']);
        $this->patchDraft($u, ['title' => '本來是日記', 'body' => '內文', 'is_prayer' => '1']); // 同一張表單（同一個 token）改成代禱

        $this->assertSame(['prayer'], DiaryDraft::where('user_id', $u->id)->pluck('kind')->all());

        // 另一張表單（不同 token）存的另一種草稿不受影響
        $this->patchDraft($u, ['title' => '另一張表單的日記', 'body' => 'x', 'draft_token' => 'tokenC3']);
        $this->patchDraft($u, ['title' => '本來是日記', 'body' => '內文改了', 'is_prayer' => '1']);
        $this->assertSame(2, DiaryDraft::where('user_id', $u->id)->count());
    }

    public function test_clearing_everything_deletes_the_draft_and_discard_button_works(): void
    {
        $u = $this->member();
        $this->patchDraft($u, ['title' => '不要了', 'body' => '']);
        $this->patchDraft($u, ['title' => '', 'body' => "  \n "])->assertOk()->assertJson(['draft' => false]);
        $this->assertSame(0, DiaryDraft::count());

        $this->patchDraft($u, ['title' => '代禱的', 'body' => 'x', 'is_prayer' => '1']);
        $this->actingAs($u)->delete(route('diaries.draft.destroy'), ['kind' => 'prayer'])->assertRedirect(route('diaries.create', ['kind' => 'prayer']));
        $this->assertSame(0, DiaryDraft::count());
    }

    public function test_guest_cannot_save_and_long_title_is_rejected_without_saving(): void
    {
        $this->patchJson(route('diaries.draft.patch'), ['title' => 'x'])->assertUnauthorized();

        $u = $this->member();
        $this->patchDraft($u, ['title' => str_repeat('長', 151), 'body' => 'x'])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->patchDraft($u, ['title' => 'x', 'body' => 'y', 'draft_token' => 'bad token!'])->assertStatus(422);
        $this->assertSame(0, DiaryDraft::count());
    }

    public function test_only_the_new_diary_form_autosaves_and_publish_button_stays(): void
    {
        $u = $this->member();
        $new = $this->actingAs($u)->get(route('diaries.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-autosave="' . route('diaries.draft.patch') . '"', $new);
        $this->assertStringContainsString('data-autosave-keep-submit', $new);
        $this->assertStringContainsString('name="draft_token"', $new);
        $this->assertStringContainsString('>發佈</button>', $new);

        $diary = $u->diaries()->create(['title' => '已經發的', 'body' => '內文', 'visibility' => 'public', 'is_prayer' => false, 'published_on' => now()->toDateString()]);
        $edit = $this->actingAs($u)->get(route('diaries.edit', $diary))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-autosave=', $edit);
        $this->assertStringNotContainsString('draft_token', $edit);

        $wall = $this->actingAs($u)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-drafts=', $wall);
        $this->assertSame(1, substr_count($wall, 'js/autosave.js'), '首頁不要把 autosave.js 載兩次');
    }

    // 已經有草稿時再存同一種：更新那一份，不會多一筆、也不會 500（小布 2026-12-02 審查）
    public function test_patch_updates_existing_draft_of_same_kind(): void
    {
        $u = \App\Models\User::factory()->create();
        \App\Models\Profile::create(['user_id' => $u->id, 'gender' => '女']);
        $this->actingAs($u)->patchJson('/diaries/draft', ['title' => '第一次', 'body' => '內容一'])->assertOk()->assertJson(['draft' => true]);
        $this->actingAs($u)->patchJson('/diaries/draft', ['title' => '第二次', 'body' => '內容二'])->assertOk()->assertJson(['draft' => true]);

        $this->assertSame(1, \App\Models\DiaryDraft::where('user_id', $u->id)->count());
        $this->assertSame('第二次', \App\Models\DiaryDraft::where('user_id', $u->id)->value('title'));
    }
}
