<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\Sms;
use Aws\Command;
use Aws\MockHandler;
use Aws\PinpointSMSVoiceV2\Exception\PinpointSMSVoiceV2Exception;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

// 照國碼選簡訊商：設定列到的國碼走 AWS，其他走台灣簡訊；每次寄都留紀錄
class SmsAwsTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['loveuno.sms.driver' => 'twsms', 'loveuno.sms.twsms_username' => 'u', 'loveuno.sms.twsms_password' => 'p',
            'loveuno.sms.aws_origination' => '49=LoveUno', 'loveuno.sms.aws_key' => 'k', 'loveuno.sms.aws_secret' => 's']);
        Http::fake(['api.twsms.com/*' => Http::response(['code' => '00000', 'text' => 'Success', 'msgid' => 265078515])]);
        Log::listen(function ($e) {
            $this->logged[] = $e->message . json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });
    }

    private function aws(Result|array ...$replies): void
    {
        $mock = new MockHandler();
        foreach ($replies as $r) {
            $mock->append(function (Command $cmd) use ($r) {
                $this->sent[] = $cmd->toArray();

                return $r instanceof Result ? $r : new PinpointSMSVoiceV2Exception('to +4915112345678 failed', $cmd, ['code' => $r[0], 'body' => ['Reason' => $r[1] ?? null]]);
            });
        }
        $this->app->instance(PinpointSMSVoiceV2Client::class, new PinpointSMSVoiceV2Client([
            'version' => '2022-03-31', 'region' => 'ap-northeast-1', 'retries' => 0, 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $mock,
        ]));
    }

    private function newMember(): User
    {
        $u = User::factory()->phoneUnverified()->create();
        Profile::create(['user_id' => $u->id, 'gender' => '女', 'birth_year' => 1990]);

        return $u;
    }

    public function test_listed_country_goes_to_aws_and_code_works(): void
    {
        $this->aws(new Result(['MessageId' => 'aws-1']));
        $u = $this->newMember();
        $this->actingAs($u)->post('/phone/send', ['phone_country' => '49', 'phone' => '015112345678'])->assertRedirect('/phone/verify');

        Http::assertNothingSent();
        $this->assertCount(1, $this->sent);
        $m = $this->sent[0];
        $this->assertSame('+4915112345678', $m['DestinationPhoneNumber']);
        $this->assertSame('LoveUno', $m['OriginationIdentity']);
        $this->assertSame('TRANSACTIONAL', $m['MessageType']);
        $this->assertSame(600, $m['TimeToLive']);
        $this->assertStringNotContainsString('STOP', $m['MessageBody'], '寄件人是名稱，對方回不了，不可以寫回 STOP');

        $row = DB::table('sms_sends')->sole();
        $this->assertSame([$u->id, '49', 'aws', 1, 'OK', 'aws-1'], [$row->user_id, $row->country, $row->provider, (int) $row->ok, $row->code, $row->message_id]);

        preg_match('/認證碼是 (\d{6})/u', $m['MessageBody'], $c);
        $this->actingAs($u)->post('/phone/verify', ['code' => $c[1]])->assertSessionHasNoErrors();
        $this->assertSame('+49-15112345678', $u->fresh()->phone);
        $all = json_encode($row) . implode('', $this->logged);
        $this->assertStringNotContainsString('15112345678', $all);
        $this->assertStringNotContainsString($c[1], $all);
    }

    public function test_other_countries_and_empty_setting_stay_on_twsms(): void
    {
        $this->aws();
        foreach ([['886', '0912345678', '49=LoveUno'], ['852', '91234567', '49=LoveUno'], ['49', '15112345678', '']] as [$country, $phone, $setting]) {
            config(['loveuno.sms.aws_origination' => $setting]);
            $this->actingAs($this->newMember())->post('/phone/send', ['phone_country' => $country, 'phone' => $phone])->assertRedirect('/phone/verify');
        }
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r['mobile'] === '4915112345678' && str_contains($r['message'], 'CCNDA簡訊：愛諾園手機認證碼'));
        $this->assertSame([], $this->sent);
        $this->assertSame(['twsms'], DB::table('sms_sends')->distinct()->pluck('provider')->all());
        $this->assertSame(['265078515'], DB::table('sms_sends')->distinct()->pluck('message_id')->all(), '台灣簡訊的編號也要存');
        $this->assertSame(['00000'], DB::table('sms_sends')->distinct()->pluck('code')->all());
    }

    public function test_log_driver_never_calls_aws(): void
    {
        config(['loveuno.sms.driver' => 'log']);
        $this->aws();
        $this->assertTrue(Sms::sendCode('+49-15112345678', '123456', 10)['ok']);
        $this->assertSame([], $this->sent);
        $this->assertSame('log', DB::table('sms_sends')->sole()->provider);
    }

    public function test_aws_errors_tell_the_member_and_keep_the_number_out_of_logs(): void
    {
        $this->aws(['ConflictException', 'DESTINATION_PHONE_NUMBER_OPTED_OUT'], ['ConflictException', 'DESTINATION_PHONE_NUMBER_NOT_VERIFIED'], ['AccessDeniedException'], ['ThrottlingException']);
        foreach (['STOP', '目前無法發送', '沒有寄出去', '沒有寄出去'] as $i => $want) {
            $u = $this->newMember();
            $this->actingAs($u)->post('/phone/send', ['phone_country' => '49', 'phone' => '1511234567' . $i])->assertSessionHasErrors('phone');
            $msg = session('errors')->first('phone');
            $this->assertStringContainsString($want, $msg);
            foreach (['人工認證', '+886-981-454-265', '會員編號', config('loveuno.contact_email')] as $how) {
                $this->assertStringContainsString($how, $msg, '寄不出去時要說怎麼改用人工認證');
            }
            $this->assertNull($u->fresh()->phone_pending, '沒寄出就不動狀態');
        }
        $this->assertSame(['ConflictException DESTINATION_PHONE_NUMBER_OPTED_OUT', 'ConflictException DESTINATION_PHONE_NUMBER_NOT_VERIFIED', 'AccessDeniedException', 'ThrottlingException'],
            DB::table('sms_sends')->orderBy('id')->pluck('code')->all());
        $this->assertSame(0, DB::table('sms_sends')->where('ok', true)->count());
        $this->assertStringNotContainsString('1511234567', implode('', $this->logged));
        Http::assertNothingSent();
    }

    public function test_missing_keys_or_wrong_setting(): void
    {
        $this->aws();
        config(['loveuno.sms.aws_secret' => '']);
        $this->assertFalse(Sms::sendCode('+49-15112345678', '123456', 10)['ok']);
        $this->assertSame('NOCONF', DB::table('sms_sends')->sole()->code);

        config(['loveuno.sms.aws_origination' => ' 49=LoveUno , 1=+18005550100,886=LoveUno,999=X,33,81=愛諾園']);
        $this->assertSame(['49' => 'LoveUno', '1' => '+18005550100'], array_combine(array_map('strval', array_keys(Sms::awsOrigins())), array_values(Sms::awsOrigins())), '台灣不可以走 AWS；寫錯的不算');
        $this->assertStringContainsString('看不懂', implode('', $this->logged));
    }

    public function test_wrong_setting_is_shown_on_the_admin_home(): void
    {
        $this->aws();
        $admin = $this->newMember();
        $admin->forceFill(['is_admin' => true])->save();
        $home = fn () => $this->actingAs($admin)->get(route('admin.home'))->assertOk();
        $home()->assertDontSee('手機認證簡訊');

        config(['loveuno.sms.aws_origination' => '49=LoveUno,44=愛諾園']);
        $home()->assertSee('第 2 項，國碼 +44')->assertDontSee('44=愛諾園')->assertSee('照舊走台灣簡訊')->assertDontSee('金鑰沒有設定');

        config(['loveuno.sms.aws_origination' => '49=LoveUno,0']); // 單獨一個 0 也是寫錯，不可以當成沒寫
        $home()->assertSee('（第 2 項）');

        // 把金鑰誤貼進這一格：畫面和日誌都不可以出現原文
        config(['loveuno.sms.aws_origination' => '49=LoveUno,,FakeSecret+Pasted/Here,44=Fake Secret']);
        $home()->assertSee('（第 3 項）')->assertSee('（第 4 項，國碼 +44）')->assertDontSee('Fake');
        $this->assertSame(['49'], array_map('strval', array_keys(Sms::awsOrigins())));
        $this->assertStringContainsString('第 3 項', implode('', $this->logged));
        $this->assertStringNotContainsString('Fake', implode('', $this->logged));

        config(['loveuno.sms.aws_origination' => '49=LoveUno', 'loveuno.sms.aws_key' => '']);
        $home()->assertSee('金鑰沒有設定')->assertSee('+49');

        config(['loveuno.sms.aws_origination' => '']);
        $home()->assertDontSee('手機認證簡訊');
    }

    public function test_text_fits_one_message_and_stop_only_for_numbers(): void
    {
        $de = Sms::awsText('123456', 10, 'LoveUno');
        $us = Sms::awsText('123456', 10, '+18005550100');
        // 要跟送 AWS 的申請稿一字不差
        $this->assertSame('【LoveUno】您的手機認證碼是 123456，10 分鐘內有效。若非本人操作請忽略。', $de);
        $this->assertSame('【LoveUno】您的驗證碼是 123456，10 分鐘內有效。若非本人操作請忽略。Reply STOP to opt out', $us);
        $this->assertLessThanOrEqual(70, mb_strlen($de));
        $this->assertLessThanOrEqual(70, mb_strlen($us));
        $this->assertStringEndsWith('Reply STOP to opt out', $us);
    }

    public function test_send_still_works_when_the_record_cannot_be_saved(): void
    {
        $this->aws(new Result(['MessageId' => 'x']));
        $this->assertTrue(Sms::sendCode('+49-15112345678', '123456', 10, 999999999)['ok']); // 沒有這個會員：外鍵擋下，存不進去
        $this->assertSame(0, DB::table('sms_sends')->count());
        $this->assertStringContainsString('寄送紀錄沒有存到', implode('', $this->logged));
    }

    public function test_records_are_pruned_and_go_with_the_account(): void
    {
        $u = $this->newMember();
        foreach ([91, 89] as $days) {
            DB::table('sms_sends')->insert(['user_id' => $u->id, 'country' => '886', 'provider' => 'twsms', 'ok' => true, 'code' => '00000', 'created_at' => now()->subDays($days)]);
        }
        $this->artisan('sms:prune-sends')->assertSuccessful();
        $this->assertSame(1, DB::table('sms_sends')->count());
        \App\Support\AccountDeleter::delete($u, '測試', $u);
        $this->assertSame(0, DB::table('sms_sends')->count());
    }

    public function test_client_setup(): void
    {
        config(['loveuno.sms.aws_region' => 'us-east-1']);
        $c = app(PinpointSMSVoiceV2Client::class);
        $this->assertSame('us-east-1', $c->getRegion());
        $this->assertSame('k', $c->getCredentials()->wait()->getAccessKeyId());
    }
}
