<?php

namespace Tests\Feature;

use App\Console\Commands\SplitLegacyVerse;
use App\Models\Profile;
use App\Models\User;
use App\Support\Bible;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SplitLegacyVerseTest extends TestCase
{
    use RefreshDatabase;

    private function profile(array $attrs): User
    {
        $u = User::factory()->create();
        Profile::create($attrs + ['user_id' => $u->id, 'gender' => '男', 'birth_year' => 1980, 'verse_book' => '', 'verse_chapter' => null, 'verse_verse' => null]);

        return $u;
    }

    public function test_parse_handles_fullwidth_halfwidth_and_alias(): void
    {
        $this->assertSame(['傳道書', 8, 15], SplitLegacyVerse::parse('我就稱讚快樂…(傳道書 8:15)'));
        $this->assertSame(['傳道書', 8, 15], SplitLegacyVerse::parse('我就稱讚快樂…（傳道書8：15） '));
        $this->assertSame(['列王紀上', 3, 9], SplitLegacyVerse::parse('求你賜我智慧…(列王記上 3:9)'));
        $this->assertNull(SplitLegacyVerse::parse('只有經文沒有出處'));
        $this->assertNull(SplitLegacyVerse::parse('沒有章(傳道書 8)'));
        $this->assertNull(SplitLegacyVerse::parse('不存在的書(某某書 1:1)'));
        $this->assertNull(SplitLegacyVerse::parse(null));
    }

    public function test_command_splits_only_legacy_rows(): void
    {
        DB::table('bible_verses')->insert([
            ['book' => Bible::bookNumber('傳道書'), 'chapter' => 8, 'verse' => 15, 'text' => '我就稱讚快樂。'],
            ['book' => Bible::bookNumber('列王紀上'), 'chapter' => 3, 'verse' => 9, 'text' => '所以求你賜我智慧。'],
        ]);
        $a = $this->profile(['verse_text' => '我就稱讚快樂。(傳道書 8:15)']);
        $b = $this->profile(['verse_text' => '所以求你賜我智慧。（列王記上 3：9）']);
        $c = $this->profile(['verse_text' => '只有經文沒有出處']);
        $d = $this->profile(['verse_text' => '經文庫沒有(傳道書 8:99)']);
        // 已經有書卷的不動
        $e = $this->profile(['verse_book' => '創世記', 'verse_chapter' => 1, 'verse_verse' => 1, 'verse_text' => '自己寫的(傳道書 8:15)']);

        $this->artisan('profiles:split-legacy-verse', ['--dry-run' => true])
            ->expectsOutputToContain('拆出書卷章節：2 筆；拆不出來：1 筆；經文庫沒有那節：1 筆')->assertSuccessful();
        $this->assertSame('', Profile::find($a->id)->verse_book); // 乾跑不改

        $this->artisan('profiles:split-legacy-verse')->assertSuccessful();
        $pa = Profile::find($a->id);
        $this->assertSame(['傳道書', 8, 15, '我就稱讚快樂。'], [$pa->verse_book, (int) $pa->verse_chapter, (int) $pa->verse_verse, $pa->verse_text]);
        $pb = Profile::find($b->id);
        $this->assertSame(['列王紀上', 3, 9, '所以求你賜我智慧。'], [$pb->verse_book, (int) $pb->verse_chapter, (int) $pb->verse_verse, $pb->verse_text]);
        $this->assertSame(['', '只有經文沒有出處'], [Profile::find($c->id)->verse_book, Profile::find($c->id)->verse_text]);
        $this->assertSame('', Profile::find($d->id)->verse_book);
        $pe = Profile::find($e->id);
        $this->assertSame(['創世記', '自己寫的(傳道書 8:15)'], [$pe->verse_book, $pe->verse_text]);

        // 再跑一次沒有東西可改（冪等）
        $this->artisan('profiles:split-legacy-verse')->expectsOutputToContain('拆出書卷章節：0 筆')->assertSuccessful();
        $this->actingAs($a)->get(route('members.show', ['user' => $a, 'tab' => 'intro']))->assertSee('我就稱讚快樂。')->assertSee('傳道書');
    }
}
