<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Carbon;

// 手機號碼與認證期限，照舊站 h2019/phone_util.php（熊叔叔 10/29「2a 都收 2b照舊站 2c一支手機 一個帳號」）。
// users.phone 存的格式也跟舊站 profile.mobilephone 一樣：台灣「09xxxxxxxx」，國外「+國碼-門號」（門號去掉開頭的 0）。
// 同一支手機只會有一種寫法，所以 users.phone 的唯一索引就能擋「一支手機一個帳號」。
class Phone
{
    public const VALID_MONTHS = 12; // 舊站 PHONE_CERT_VALID_MONTHS：認證日起 12 個月，過了要重新認證

    // 常用的國碼，排在選單最前面（舊站 phone_country_list() 的 19 個，順序照舊）
    public const COUNTRIES = [
        '886' => '台灣 +886', '852' => '香港 +852', '853' => '澳門 +853', '86' => '中國大陸 +86',
        '65' => '新加坡 +65', '60' => '馬來西亞 +60', '81' => '日本 +81', '82' => '韓國 +82',
        '63' => '菲律賓 +63', '62' => '印尼 +62', '66' => '泰國 +66', '84' => '越南 +84',
        '91' => '印度 +91', '1' => '美國／加拿大 +1', '61' => '澳洲 +61', '64' => '紐西蘭 +64',
        '44' => '英國 +44', '49' => '德國 +49', '33' => '法國 +33',
    ];

    // 其他國家和地區（熊叔叔 2027-01-01 TG「那要補上去」）。幾個地方共用一個國碼的寫在同一項；牙買加、波多黎各等也是 +1
    public const MORE_COUNTRIES = [
        '亞洲' => [
            '855' => '柬埔寨 +855', '856' => '寮國 +856', '95' => '緬甸 +95', '673' => '汶萊 +673', '670' => '東帝汶 +670', '976' => '蒙古 +976',
            '850' => '北韓 +850', '92' => '巴基斯坦 +92', '880' => '孟加拉 +880', '94' => '斯里蘭卡 +94', '977' => '尼泊爾 +977', '975' => '不丹 +975',
            '960' => '馬爾地夫 +960', '93' => '阿富汗 +93', '998' => '烏茲別克 +998', '996' => '吉爾吉斯 +996', '992' => '塔吉克 +992', '993' => '土庫曼 +993',
        ],
        '中東、高加索' => [
            '90' => '土耳其 +90', '972' => '以色列 +972', '970' => '巴勒斯坦 +970', '962' => '約旦 +962', '961' => '黎巴嫩 +961', '963' => '敘利亞 +963',
            '964' => '伊拉克 +964', '98' => '伊朗 +98', '966' => '沙烏地阿拉伯 +966', '971' => '阿拉伯聯合大公國 +971', '974' => '卡達 +974', '973' => '巴林 +973',
            '965' => '科威特 +965', '968' => '阿曼 +968', '967' => '葉門 +967', '995' => '喬治亞 +995', '374' => '亞美尼亞 +374', '994' => '亞塞拜然 +994',
        ],
        '歐洲' => [
            '34' => '西班牙 +34', '351' => '葡萄牙 +351', '39' => '義大利／梵蒂岡 +39', '41' => '瑞士 +41', '43' => '奧地利 +43', '31' => '荷蘭 +31',
            '32' => '比利時 +32', '352' => '盧森堡 +352', '353' => '愛爾蘭 +353', '45' => '丹麥 +45', '46' => '瑞典 +46', '47' => '挪威 +47',
            '358' => '芬蘭 +358', '354' => '冰島 +354', '48' => '波蘭 +48', '420' => '捷克 +420', '421' => '斯洛伐克 +421', '36' => '匈牙利 +36',
            '40' => '羅馬尼亞 +40', '359' => '保加利亞 +359', '30' => '希臘 +30', '357' => '賽普勒斯 +357', '356' => '馬爾他 +356', '372' => '愛沙尼亞 +372',
            '371' => '拉脫維亞 +371', '370' => '立陶宛 +370', '7' => '俄羅斯／哈薩克 +7', '380' => '烏克蘭 +380', '375' => '白俄羅斯 +375', '373' => '摩爾多瓦 +373',
            '381' => '塞爾維亞 +381', '385' => '克羅埃西亞 +385', '386' => '斯洛維尼亞 +386', '387' => '波士尼亞與赫塞哥維納 +387', '382' => '蒙特內哥羅 +382', '389' => '北馬其頓 +389',
            '355' => '阿爾巴尼亞 +355', '383' => '科索沃 +383', '423' => '列支敦斯登 +423', '377' => '摩納哥 +377', '376' => '安道爾 +376', '378' => '聖馬利諾 +378',
            '350' => '直布羅陀 +350', '298' => '法羅群島 +298', '299' => '格陵蘭 +299',
        ],
        '美洲' => [
            '52' => '墨西哥 +52', '55' => '巴西 +55', '54' => '阿根廷 +54', '56' => '智利 +56', '51' => '秘魯 +51', '57' => '哥倫比亞 +57',
            '58' => '委內瑞拉 +58', '593' => '厄瓜多 +593', '591' => '玻利維亞 +591', '595' => '巴拉圭 +595', '598' => '烏拉圭 +598', '592' => '蓋亞那 +592',
            '597' => '蘇利南 +597', '594' => '法屬圭亞那 +594', '507' => '巴拿馬 +507', '506' => '哥斯大黎加 +506', '505' => '尼加拉瓜 +505', '504' => '宏都拉斯 +504',
            '503' => '薩爾瓦多 +503', '502' => '瓜地馬拉 +502', '501' => '貝里斯 +501', '53' => '古巴 +53', '509' => '海地 +509', '590' => '瓜地洛普 +590',
            '596' => '馬丁尼克 +596', '297' => '阿魯巴 +297', '599' => '古拉索／荷屬加勒比 +599', '508' => '聖皮埃與密克隆 +508', '500' => '福克蘭群島 +500',
        ],
        '非洲' => [
            '27' => '南非 +27', '20' => '埃及 +20', '234' => '奈及利亞 +234', '254' => '肯亞 +254', '255' => '坦尚尼亞 +255', '256' => '烏干達 +256',
            '251' => '衣索比亞 +251', '233' => '迦納 +233', '237' => '喀麥隆 +237', '225' => '象牙海岸 +225', '221' => '塞內加爾 +221', '212' => '摩洛哥 +212',
            '213' => '阿爾及利亞 +213', '216' => '突尼西亞 +216', '218' => '利比亞 +218', '249' => '蘇丹 +249', '211' => '南蘇丹 +211', '243' => '剛果民主共和國 +243',
            '242' => '剛果共和國 +242', '244' => '安哥拉 +244', '260' => '尚比亞 +260', '263' => '辛巴威 +263', '258' => '莫三比克 +258', '265' => '馬拉威 +265',
            '264' => '納米比亞 +264', '267' => '波札那 +267', '266' => '賴索托 +266', '268' => '史瓦帝尼 +268', '261' => '馬達加斯加 +261', '230' => '模里西斯 +230',
            '248' => '塞席爾 +248', '262' => '留尼旺／馬約特 +262', '269' => '葛摩 +269', '250' => '盧安達 +250', '257' => '蒲隆地 +257', '252' => '索馬利亞 +252',
            '253' => '吉布地 +253', '291' => '厄利垂亞 +291', '220' => '甘比亞 +220', '222' => '茅利塔尼亞 +222', '223' => '馬利 +223', '224' => '幾內亞 +224',
            '245' => '幾內亞比索 +245', '226' => '布吉納法索 +226', '227' => '尼日 +227', '228' => '多哥 +228', '229' => '貝南 +229', '231' => '賴比瑞亞 +231',
            '232' => '獅子山 +232', '235' => '查德 +235', '236' => '中非 +236', '238' => '維德角 +238', '239' => '聖多美普林西比 +239', '240' => '赤道幾內亞 +240',
            '241' => '加彭 +241', '290' => '聖赫倫那 +290', '247' => '亞森欣島 +247', '246' => '英屬印度洋領地 +246',
        ],
        '大洋洲' => [
            '679' => '斐濟 +679', '675' => '巴布亞紐幾內亞 +675', '677' => '索羅門群島 +677', '678' => '萬那杜 +678', '680' => '帛琉 +680', '692' => '馬紹爾群島 +692',
            '691' => '密克羅尼西亞聯邦 +691', '674' => '諾魯 +674', '688' => '吐瓦魯 +688', '686' => '吉里巴斯 +686', '676' => '東加 +676', '685' => '薩摩亞 +685',
            '682' => '庫克群島 +682', '683' => '紐埃 +683', '690' => '托克勞 +690', '687' => '新喀里多尼亞 +687', '689' => '法屬玻里尼西亞 +689', '681' => '瓦利斯和富圖納 +681',
            '672' => '諾福克島 +672',
        ],
    ];

    // 國內撥號要加、國際寫法要拿掉的字頭（開頭的 0 另外處理）：國碼 => [字頭, 含字頭的總長度]。
    // 例：俄羅斯 8 916 123 45 67 和 916 123 45 67 是同一支，不拿掉就能用兩種寫法開兩個帳號（libphonenumber 的資料，2027-01-02）
    private const TRUNK = ['1' => ['1', 11], '7' => ['8', 11], '36' => ['06', 11], '375' => ['80', 11], '692' => ['1', 8], '993' => ['8', 9]];

    // 手機號碼開頭的 0 是號碼的一部分、國際寫法也要留著的國家（拿掉的話，跟 WhatsApp 來訊的號碼會對不起來）
    private const KEEP_ZERO = ['225', '229', '241', '242'];

    // 手機號碼比 6 碼短的地方
    private const SHORT = ['247', '290', '500', '677', '682', '683', '690'];

    // 選單用：常用的一組，其他照洲別分組
    public static function countryOptions(): array
    {
        return ['常用' => self::COUNTRIES] + self::MORE_COUNTRIES;
    }

    public static function countryName(string $country): ?string
    {
        foreach (self::countryOptions() as $group) {
            if (isset($group[$country])) {
                return $group[$country];
            }
        }

        return null;
    }

    // 這個國碼寄不寄簡訊（config loveuno.sms_countries）。不寄的：收下號碼，請會員用 WhatsApp 或寫信，由同工人工認證。
    // 沒列在設定裡的一律不寄：畫面不能寫「已寄出」卻永遠等不到
    public static function sendsSms(string $country): bool
    {
        return in_array($country, config('loveuno.sms_countries'), true);
    }

    // 等同工人工認證的號碼（會員填過、國碼不寄簡訊）
    public static function awaitsManual(?string $pending): bool
    {
        return filled($pending) && ! self::sendsSms(self::split($pending)[0]);
    }

    // 舊站 phone_country_from_live_place()：居住地是國外的，國碼先幫忙選好
    private const PLACE_COUNTRY = [
        '香港' => '852', '澳門' => '853', '中國大陸' => '86', '新加坡' => '65', '馬來西亞' => '60', '日本' => '81',
        '韓國' => '82', '菲律賓' => '63', '印尼' => '62', '泰國' => '66', '印度' => '91', '美國' => '1',
        '加拿大' => '1', '北美洲' => '1', '澳洲' => '61', '紐西蘭' => '64',
    ];

    public static function countryFromPlace(?string $place): string
    {
        return self::PLACE_COUNTRY[trim((string) $place)] ?? '886';
    }

    // 檢查格式（照舊站 phone_validate 的規則與用字）。通過回 [存進資料庫的寫法, null]，不通過回 [null, 錯誤訊息]
    public static function normalize(string $country, string $mobile): array
    {
        $mobile = preg_replace('/[\s-]/', '', $mobile);
        if (self::countryName($country) === null) {
            return [null, '請選擇國碼。'];
        }
        if ($mobile === '') {
            return [null, '請輸入手機號碼。'];
        }
        if (! ctype_digit($mobile)) {
            return [null, '手機號碼只能填數字，不要輸入國碼、+ 號。'];
        }
        if ($country === '886') {
            return preg_match('/^09\d{8}$/', $mobile)
                ? [$mobile, null]
                : [null, '台灣的手機號碼是 09 開頭的 10 碼，例如 0912345678。'];
        }
        [$trunk, $len] = self::TRUNK[$country] ?? ['', 0];
        if ($trunk !== '' && strlen($mobile) === $len && str_starts_with($mobile, $trunk)) {
            $mobile = substr($mobile, strlen($trunk));
        }
        $local = (in_array($country, self::KEEP_ZERO, true) ? '0' : '') . ltrim($mobile, '0');
        $min = in_array($country, self::SHORT, true) ? 4 : 6;
        if (strlen($local) < $min || strlen($local) > 15) {
            return [null, sprintf('國外的手機號碼請填 %d～15 碼（不含國碼）。', $min)];
        }

        return ['+' . $country . '-' . $local, null];
    }

    // 已經存著的號碼，換成現在的寫法（例：舊版把 +1 的 12025550123 整串存起來）。換不了的照原樣回傳
    public static function canonical(string $stored): string
    {
        [$country, $local] = self::split($stored);

        return self::normalize($country, $local)[0] ?? $stored;
    }

    // 拆回 [國碼, 門號]，表單預填用
    public static function split(?string $phone): array
    {
        if ($phone && preg_match('/^\+(\d{1,3})-(\d+)$/', $phone, $m)) {
            return [$m[1], $m[2]];
        }

        return ['886', (string) $phone];
    }

    // 送給 TwSMS 的號碼：台灣 09xxxxxxxx；國外「國碼＋門號」（舊站 phone_to_twsms，TwSMS API 4.0）
    public static function toTwsms(string $phone): string
    {
        [$country, $local] = self::split($phone);

        return $country === '886' ? $local : $country . $local;
    }

    // 協會手機的國際寫法（0981-454-265 → +886 981-454-265），國外會員傳 WhatsApp、簡訊用
    public static function helpIntl(): string
    {
        return '+886 ' . ltrim((string) config('loveuno.help_sms_number'), '0');
    }

    // 認證到期的那一刻：認證日 + 12 個月
    public static function expiresAt(?Carbon $verifiedAt): ?Carbon
    {
        return $verifiedAt?->copy()->addMonthsNoOverflow(self::VALID_MONTHS);
    }

    // 早於這個時間認證的已經過期
    public static function cutoff(): Carbon
    {
        return now()->subMonthsNoOverflow(self::VALID_MONTHS);
    }

    // 到期時一起清掉：認證、以及認證還有效時填了但沒換成的號碼（不然幾個月後會拿那個舊的來認證）
    public const EXPIRED = ['phone_verified_at' => null, 'phone_manual_at' => null, 'phone_pending' => null, 'phone_code_hash' => null, 'phone_code_expires_at' => null];

    // 後台手動通過時會記成哪支號碼：他這次填的；沒有填就是原本認證過的。
    // 認證還有效的，只有想換成不寄簡訊的國家的號碼才能在後台換（回傳 null＝不用通過）
    public static function toApprove(User $user): ?string
    {
        $valid = $user->phone_verified_at !== null && $user->phone_verified_at->gte(self::cutoff());
        if ($valid) {
            return self::awaitsManual($user->phone_pending) ? $user->phone_pending : null;
        }
        if ($user->phone_verified_at !== null) { // 到期了、還沒有被清掉
            return (string) $user->phone;
        }

        return (string) ($user->phone_pending ?: $user->phone);
    }

    // 過期了就把認證拿掉（號碼留著，重新認證時預填、也還是擋別人用）。回傳有沒有拿掉
    public static function expireIfDue(User $user): bool
    {
        if ($user->phone_verified_at === null || $user->phone_verified_at->gte(self::cutoff())) {
            return false;
        }
        $user->forceFill(self::EXPIRED)->save();

        return true;
    }
}
