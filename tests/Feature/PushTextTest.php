<?php

namespace Tests\Feature;

use App\Models\Friendship;
use App\Models\Meetup;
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

// 推播文字（熊叔叔 12/18 TG「應該要準確一點」「不要重複兩次愛諾園」「誰做了什麼就好 不用內容」）：
// 標題寫誰做了什麼、不寫站名，內文不放紙條／禮物／約會內容，只在還有別的未讀時寫「還有 N 則未讀」
class PushTextTest extends TestCase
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

    private function member(string $name, string $gender = '女'): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990]);
        Points::daily($u, 'daily_login');
        Points::award($u, 'test', 'seed', 50, '測試');
        $this->actingAs($u)->postJson('/push/subscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/' . $u->id, 'keys' => ['p256dh' => 'p', 'auth' => 'a']])->assertOk();

        return $u->fresh();
    }

    private function summary(User $u): array
    {
        return $this->actingAs($u)->getJson('/push/summary')->assertOk()->json();
    }

    private function assertNoContent(array $s, string ...$secrets): void
    {
        $this->assertStringNotContainsString('愛諾園', $s['title']);
        foreach ($secrets as $x) {
            $this->assertStringNotContainsString($x, $s['title'] . $s['body']);
        }
    }

    public function test_note_new_and_reply_say_who_did_what_without_content(): void
    {
        $a = $this->member('小明', '男');
        $b = $this->member('小華');
        Friendship::raise($a, $b, 1);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '祕密標題', 'body' => '祕密內文']);
        $s = $this->summary($b);
        $this->assertSame('小明 傳了一張紙條給您', $s['title']);
        $this->assertSame('', $s['body']);
        $this->assertStringContainsString('/notes/thread/', $s['url']);
        $this->assertNoContent($s, '祕密標題', '祕密內文');

        // 小華回覆 → 小明收到「回覆了您的紙條」
        $root = \App\Models\Note::sole();
        $this->actingAs($b)->post("/notes/{$a->id}", ['thread' => $root->id, 'body' => '回覆內文']);
        $s = $this->summary($a);
        $this->assertSame('小華 回覆了您的紙條', $s['title']);
        $this->assertNoContent($s, '回覆內文');
    }

    public function test_gift_title_and_more_unread_count(): void
    {
        $a = $this->member('小明', '男');
        $b = $this->member('小華');
        Friendship::raise($a, $b, 1);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '內文']); // 先有 1 封沒讀的紙條
        $this->actingAs($a)->post("/members/{$b->id}/gift", ['step' => 'send', 'item' => 11, 'message' => '願主祝福你'])->assertRedirect();
        $s = $this->summary($b);
        $this->assertSame('小明 送您一份禮物', $s['title']);
        $this->assertSame('還有 1 則未讀', $s['body']); // 禮物本身不算，另外那封紙條算
        $this->assertSame(route('gifts.index'), $s['url']);
        $this->assertNoContent($s, '願主祝福你', \App\Models\Gift::ITEMS[11]);
    }

    public function test_meetup_invite_and_reply(): void
    {
        $he = $this->member('弟兄', '男');
        $she = $this->member('姊妹');
        Friendship::raise($he, $she, 2);
        $this->actingAs($he)->post("/members/{$she->id}/date", ['meet_on' => today()->addDays(7)->toDateString(), 'meet_time' => '10:30',
            'place' => '祕密地點', 'activity' => 'sunday', 'company' => 'friends', 'message' => '祕密留言'])->assertRedirect();
        $m = Meetup::sole();
        $s = $this->summary($she);
        $this->assertSame('弟兄 邀請您約會', $s['title']);
        $this->assertSame('', $s['body']);
        $this->assertSame(route('meetups.show', $m), $s['url']);
        $this->assertNoContent($s, '祕密地點', '祕密留言');

        $this->actingAs($she)->post("/dates/{$m->id}/respond", ['decision' => 'accept', 'reply' => '好啊'])->assertRedirect();
        $s = $this->summary($he);
        $this->assertSame('姊妹 接受了您的約會邀請', $s['title']);
        $this->assertNoContent($s, '好啊');
    }

    public function test_fallback_without_cached_text_has_no_site_name(): void
    {
        $a = $this->member('小明', '男');
        $b = $this->member('小華');
        Friendship::raise($a, $b, 1);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '內文']);
        Cache::forget(WebPush::lastKey($b->id)); // 快取過期或清掉：退回總數說法
        $s = $this->summary($b);
        $this->assertSame('您有 1 封新紙條', $s['title']);
        $this->assertSame('', $s['body']);
        $this->assertNoContent($s, '標題', '內文');
    }

    public function test_service_worker_fallback_has_no_site_name(): void
    {
        $js = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("title: '您有新的消息', body: ''", $js);
        $this->assertStringNotContainsString("title: '愛諾園'", $js);
    }

    public function test_cached_text_is_per_user(): void
    {
        $a = $this->member('小明', '男');
        $b = $this->member('小華');
        $c = $this->member('旁人');
        Friendship::raise($a, $b, 1);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '內文']);
        $this->assertSame('您有新的消息', $this->summary($c)['title']); // 別人抓不到小華的推播文字
    }
}
