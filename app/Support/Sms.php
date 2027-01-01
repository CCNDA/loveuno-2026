<?php

namespace App\Support;

use Aws\Exception\AwsException;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

// 寄簡訊。SMS_DRIVER=log（預設，測試站：只寫進 laravel.log，不花錢）或 twsms（正式站：台灣簡訊，熊叔叔 10/29「沿用」舊站帳號）。
// 正式站（twsms）時，SMS_AWS_ORIGINATION 列到的國碼改走 AWS End User Messaging（熊叔叔 2027-01-01「試試看 AWS」）；清空就全部回台灣簡訊。
// TwSMS 的寫法照舊站 h2019/sms.php；帳密只放 .env（TWSMS_USERNAME／TWSMS_PASSWORD），不進 git、不印出來。
class Sms
{
    public const TWSMS_SEND_URL = 'https://api.twsms.com/json/sms_send.php';

    // 寄送紀錄（sms_sends）留幾天：夠查「有沒有送到」就好
    public const KEEP_DAYS = 90;

    // 寄手機認證碼。$phone 是 users.phone 的寫法（09xxxxxxxx 或 +國碼-門號），照國碼決定走哪一家，每次都留一筆紀錄。
    // 回傳 ['ok' => bool, 'message' => 給會員看的話（失敗時）]
    public static function sendCode(string $phone, string $code, int $minutes, ?int $userId = null): array
    {
        [$country, $local] = Phone::split($phone);
        $origin = self::awsOrigins()[$country] ?? null;
        if ($origin !== null && config('loveuno.sms.driver') === 'twsms') {
            $provider = 'aws';
            $r = self::sendAws('+' . $country . $local, self::awsText($code, $minutes, $origin), $minutes * 60, $origin);
        } else {
            $provider = config('loveuno.sms.driver') === 'twsms' ? 'twsms' : 'log';
            $r = self::send(Phone::toTwsms($phone), sprintf('CCNDA簡訊：愛諾園手機認證碼 %s，%d 分鐘內有效。', $code, $minutes), $minutes * 60);
        }
        self::record($userId, $country, $provider, $r);

        return ['ok' => $r['ok'], 'message' => $r['message']];
    }

    // SMS_AWS_ORIGINATION：國碼=寄件身分，逗號分開，例如「49=LoveUno,1=+18005550100」。寄件身分是 AWS 核准的名稱或號碼。
    // 寫錯的那一項不算（照舊走台灣簡訊），並記錯誤
    public static function awsOrigins(): array
    {
        [$out, $bad] = self::parseOrigins();
        foreach ($bad as $where) {
            Log::error('Sms: SMS_AWS_ORIGINATION 有一項看不懂，那一項沒有用', ['where' => $where]);
        }

        return $out;
    }

    // 後台首頁要給管理員看的設定問題；沒有問題回空陣列
    public static function settingErrors(): array
    {
        [$out, $bad] = self::parseOrigins();
        $err = array_map(fn ($where) => "手機認證簡訊的國碼設定有一項寫錯（{$where}）。那個國家現在照舊走台灣簡訊，可能收不到，請找工程同工修改。", $bad);
        if ($out !== [] && ((string) config('loveuno.sms.aws_key') === '' || (string) config('loveuno.sms.aws_secret') === '')) {
            $err[] = '國外手機認證簡訊的金鑰沒有設定，國碼 ' . implode('、', array_map(fn ($c) => '+' . $c, array_keys($out))) . ' 的會員收不到認證碼，請找工程同工設定。';
        }

        return $err;
    }

    // 回傳 [看得懂的 國碼=>寄件身分, 看不懂的是哪幾項]。看不懂的只說第幾項和國碼，不留原文：可能是誤貼的金鑰，不能進日誌或畫面
    private static function parseOrigins(): array
    {
        $out = $bad = [];
        foreach (array_map('trim', explode(',', (string) config('loveuno.sms.aws_origination'))) as $i => $item) {
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(\d{1,3})=([A-Za-z0-9_:\/+-]{1,256})$/', $item, $m) && isset(Phone::COUNTRIES[$m[1]]) && $m[1] !== '886') {
                $out[$m[1]] = $m[2];
            } else {
                $bad[] = '第 ' . ($i + 1) . ' 項' . (preg_match('/^(\d{1,3})=/', $item, $m) ? '，國碼 +' . $m[1] : '');
            }
        }

        return [$out, $bad];
    }

    // 寄件身分是號碼的才收得到回覆，才寫「回 STOP 退訂」；是名稱的（例如德國）對方回不了。整則 70 字以內＝一封的錢
    public static function awsText(string $code, int $minutes, string $origin): string
    {
        // 這兩句要跟送 AWS 的申請稿一字不差，改這裡要先改申請
        return str_starts_with($origin, '+')
            ? sprintf('【LoveUno】您的驗證碼是 %s，%d 分鐘內有效。若非本人操作請忽略。Reply STOP to opt out', $code, $minutes)
            : sprintf('【LoveUno】您的手機認證碼是 %s，%d 分鐘內有效。若非本人操作請忽略。', $code, $minutes);
    }

    private static function sendAws(string $mobile, string $text, int $ttl, string $origin): array
    {
        if ((string) config('loveuno.sms.aws_key') === '' || (string) config('loveuno.sms.aws_secret') === '') {
            Log::error('Sms: SMS_AWS_KEY／SMS_AWS_SECRET 沒有設定，沒有寄出');

            return ['ok' => false, 'message' => '簡訊服務還沒設定好。' . self::manualHelp(), 'code' => 'NOCONF', 'msgid' => ''];
        }
        try {
            $res = app(PinpointSMSVoiceV2Client::class)->sendTextMessage([
                'DestinationPhoneNumber' => $mobile,
                'OriginationIdentity' => $origin,
                'MessageBody' => $text,
                'MessageType' => 'TRANSACTIONAL',
                'TimeToLive' => max(5, min(259200, $ttl)),
            ]);

            return ['ok' => true, 'message' => '', 'code' => 'OK', 'msgid' => (string) ($res['MessageId'] ?? '')];
        } catch (AwsException $e) {
            // 只記代碼和原因：AWS 的錯誤全文可能帶號碼
            $code = trim(($e->getAwsErrorCode() ?: 'CONNECT') . ' ' . (is_string($e->get('Reason')) ? $e->get('Reason') : ''));
        } catch (Throwable $e) {
            $code = class_basename($e);
        }
        Log::warning('Sms: AWS 沒有寄出', ['code' => $code, 'mobile' => self::mask($mobile)]);

        return ['ok' => false, 'message' => match (true) {
            str_contains($code, 'OPTED_OUT') => '這個門號之前回覆過 STOP，不收我們的簡訊。' . self::manualHelp(),
            str_contains($code, 'DESTINATION_') => '這個門號目前無法發送認證簡訊。' . self::manualHelp(),
            default => '簡訊沒有寄出去，請稍後再試。' . self::manualHelp(),
        }, 'code' => $code, 'msgid' => ''];
    }

    // 簡訊寄不出去時，告訴會員怎麼改用人工認證（跟認證頁下面那段說明一樣的做法）。走 AWS 的都是國外手機，號碼要寫 +886 才傳得到
    private static function manualHelp(): string
    {
        return '也可以改用人工認證：用這支手機傳簡訊到協會手機 ' . preg_replace('/^0/', '+886-', (string) config('loveuno.help_sms_number')) . '，內容寫您的會員編號；或寫信到 ' . config('loveuno.contact_email') . '。';
    }

    // 會員說「沒收到」時，用簡訊編號去跟簡訊商查。只存國碼，不存號碼、認證碼；記不進去也不可以害認證碼寄不出去
    private static function record(?int $userId, string $country, string $provider, array $r): void
    {
        try {
            DB::table('sms_sends')->insert([
                'user_id' => $userId,
                'country' => $country,
                'provider' => $provider,
                'ok' => $r['ok'],
                'code' => mb_substr((string) ($r['code'] ?? ''), 0, 100),
                'message_id' => mb_substr((string) ($r['msgid'] ?? ''), 0, 100) ?: null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('Sms: 寄送紀錄沒有存到', ['error' => class_basename($e)]);
        }
    }

    // 直接走台灣簡訊（或 log）。回傳另外帶 code＝簡訊商回應代碼、msgid＝簡訊編號
    public static function send(string $mobile, string $text, int $expirySeconds): array
    {
        $driver = (string) config('loveuno.sms.driver', 'log');
        if ($driver !== 'twsms' && app()->isProduction()) {
            Log::critical('Sms: 正式站的 SMS_DRIVER 不是 twsms，沒有寄出（log 模式會把認證碼寫進記錄檔）');

            return ['ok' => false, 'message' => '簡訊服務還沒設定好，請寫信跟我們聯繫。', 'code' => 'NOCONF'];
        }
        if ($driver !== 'twsms') {
            Log::info('簡訊（SMS_DRIVER=log，沒有真的寄出）', ['mobile' => $mobile, 'text' => $text]);

            return ['ok' => true, 'message' => '', 'code' => 'LOG'];
        }

        $user = (string) config('loveuno.sms.twsms_username');
        $pass = (string) config('loveuno.sms.twsms_password');
        if ($user === '' || $pass === '') {
            Log::error('Sms: TWSMS_USERNAME／TWSMS_PASSWORD 沒有設定，沒有寄出');

            return ['ok' => false, 'message' => '簡訊服務還沒設定好，請寫信跟我們聯繫。', 'code' => 'NOCONF'];
        }
        try {
            $res = Http::asForm()->timeout(20)->connectTimeout(10)->post(self::TWSMS_SEND_URL, [
                'username' => $user,
                'password' => $pass,
                'mobile' => $mobile,
                'message' => $text,
                'expirytime' => max(300, min(28800, $expirySeconds)), // TwSMS 允許 300～28800 秒
            ]);
            $code = (string) ($res->json('code') ?? '');
            $msgid = is_scalar($res->json('msgid')) ? (string) $res->json('msgid') : '';
        } catch (Throwable $e) {
            Log::error('Sms: 連不上 TwSMS', ['error' => $e->getMessage()]); // 不記 $user／$pass

            return ['ok' => false, 'message' => '現在連不上簡訊服務，請稍後再試，或寫信跟我們聯繫。', 'code' => 'CONNECT'];
        }
        if ($code === '00000') {
            return ['ok' => true, 'message' => '', 'code' => $code, 'msgid' => $msgid];
        }
        Log::warning('Sms: TwSMS 回錯誤碼', ['code' => $code, 'mobile' => self::mask($mobile)]);

        return ['ok' => false, 'message' => self::userMessage($code), 'code' => $code !== '' ? $code : 'PARSE', 'msgid' => $msgid];
    }

    // 記錄檔裡的手機只留前 4 碼和後 3 碼
    public static function mask(string $mobile): string
    {
        return strlen($mobile) >= 7 ? substr($mobile, 0, 4) . '***' . substr($mobile, -3) : '***';
    }

    // 錯誤碼對給會員看的話（照舊站 twsms_user_message）
    private static function userMessage(string $code): string
    {
        return match ($code) {
            '00020' => '簡訊發送額度不足，請寫信跟我們聯繫。',
            '00031', '00120' => '這個門號目前無法發送認證簡訊，請寫信跟我們聯繫。',
            '00200' => '簡訊發送設定有誤，我們會處理，請稍後再試或寫信跟我們聯繫。',
            default => '簡訊沒有寄出去，請稍後再試，或寫信跟我們聯繫。',
        };
    }
}
