<?php

namespace Tests\Feature;

use App\Models\AlbumPhoto;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 讀圖路由限流（Asana 1220767466375779；熊叔叔 12/19 14:35 TG 甲案，小雙交辦 1a28d04d）：
// /album/{photo}、/photos/{user}、/diaries/{diary}/image 每位會員每分鐘 180 次（三條共用一個額度），第 181 次回 429
// （日記附圖 12/19 晚熊叔叔 TG #16「加」）
class PhotoReadThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $name, string $gender = '女'): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990, 'live_place' => '台北市']);

        return $u;
    }

    public function test_member_list_page_with_all_its_avatars_is_not_throttled(): void
    {
        Storage::fake('local');
        $viewer = $this->member('看的人', '男');
        $viewer->profile->forceFill(['preferences_saved_at' => now()])->save(); // 設過交友條件才列得出會員
        for ($i = 0; $i < 14; $i++) {
            $this->member('會員' . $i)->profile->forceFill(['photo_path' => 'photos/p' . $i . '.jpg', 'photo_status' => 'approved', 'photo_updated_at' => now()])->save();
        }
        // 會員列表頁＋頁上每張頭像，連續瀏覽 5 頁的量都不會被擋
        for ($round = 0; $round < 5; $round++) {
            $html = $this->actingAs($viewer)->get(route('members.index'))->assertOk()->getContent();
            preg_match_all('#/photos/(\d+)#', $html, $m);
            $this->assertGreaterThanOrEqual(10, count(array_unique($m[1])), '列表頁要真的有頭像網址，不然這條測不到東西');
            foreach (array_unique($m[1]) as $id) {
                $this->assertNotSame(429, $this->actingAs($viewer)->get('/photos/' . $id . '?s=t')->getStatusCode());
            }
        }
    }

    public function test_181st_read_in_a_minute_is_429_and_other_members_unaffected(): void
    {
        $viewer = $this->member('一直抓的人');
        $other = $this->member('別人');
        $target = $this->member('被看的人');
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $target->id, 'path' => 'album/none.jpg', 'status' => 'approved'])->save();

        // 兩條路由共用額度：頭像 90 次＋相簿 90 次＝180 次都不擋
        for ($i = 0; $i < 90; $i++) {
            $this->assertNotSame(429, $this->actingAs($viewer)->get(route('photos.show', $target))->getStatusCode(), "photos 第 " . ($i + 1) . " 次");
            $this->assertNotSame(429, $this->actingAs($viewer)->get(route('album.show', $ph))->getStatusCode(), "album 第 " . ($i + 1) . " 次");
        }
        $this->actingAs($viewer)->get(route('photos.show', $target))->assertStatus(429);
        $this->actingAs($viewer)->get(route('album.show', $ph))->assertStatus(429);
        // 別的會員不受影響（依會員計次）
        $this->assertNotSame(429, $this->actingAs($other)->get(route('photos.show', $target))->getStatusCode());
        // 一分鐘後恢復
        $this->travel(61)->seconds();
        $this->assertNotSame(429, $this->actingAs($viewer)->get(route('photos.show', $target))->getStatusCode());
    }

    public function test_diary_image_shares_the_photo_quota(): void
    {
        $viewer = $this->member('一直抓的人');
        $target = $this->member('被看的人');
        $ph = new AlbumPhoto;
        $ph->forceFill(['user_id' => $target->id, 'path' => 'album/none.jpg', 'status' => 'approved'])->save();
        $d = $target->diaries()->create(['title' => '有附圖', 'body' => '內文', 'visibility' => 'public', 'published_on' => now()->toDateString()]);
        $d->forceFill(['image_path' => 'diary/none.jpg', 'image_updated_at' => now()])->save();

        // 頭像 60＋相簿 60＋日記附圖 60＝180 次都不擋
        for ($i = 0; $i < 60; $i++) {
            $this->assertNotSame(429, $this->actingAs($viewer)->get(route('photos.show', $target))->getStatusCode());
            $this->assertNotSame(429, $this->actingAs($viewer)->get(route('album.show', $ph))->getStatusCode());
            $this->assertNotSame(429, $this->actingAs($viewer)->get(route('diaries.image', $d) . '?s=m')->getStatusCode(), '日記附圖第 ' . ($i + 1) . ' 次');
        }
        // 第 181 次：日記附圖、頭像都擋（同一個額度）
        $this->actingAs($viewer)->get(route('diaries.image', $d))->assertStatus(429);
        $this->actingAs($viewer)->get(route('photos.show', $target))->assertStatus(429);
        // 日記本文頁不吃讀圖額度
        $this->actingAs($viewer)->get(route('diaries.show', $d))->assertOk();
    }

    public function test_other_pages_do_not_eat_the_photo_quota(): void
    {
        $viewer = $this->member('看的人');
        $target = $this->member('被看的人');
        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($viewer)->get(route('members.index'))->assertOk();
        }
        for ($i = 0; $i < 180; $i++) {
            $this->assertNotSame(429, $this->actingAs($viewer)->get(route('photos.show', $target))->getStatusCode());
        }
        $this->actingAs($viewer)->get(route('photos.show', $target))->assertStatus(429);
    }
}
