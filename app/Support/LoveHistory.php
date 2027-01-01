<?php

namespace App\Support;

// 戀愛履歷（熊叔叔 10/29「3A」：照舊站做問卷）。題目照舊站 member/profile3.php 的錯誤訊息，
// 選項照舊站 website/data/cv*.txt，key 也沿用舊站欄位名（cvcurrent…），舊站資料匯入才對得上。
class LoveHistory
{
    private const FEEL = ['不確定', '很想嘗試看看', '緣分到了就不介意', '不太能接受', '完全不能接受', '看神的帶領', '保留'];

    // key => [題目, 選項]
    public const QUESTIONS = [
        'cvcurrent' => ['目前的感情狀態', ['單身中，尋找有緣人', '已經有喜歡的對象', '幸福熱戀中 / 已婚', '自己也不確定', '不想談戀愛', '保留']],
        'cvpast' => ['戀愛經驗', ['沒有戀愛經驗', '只談過一次戀愛', '2~3次戀愛經驗', '3~5次戀愛經驗', '5次以上戀愛經驗', '保留']],
        'cvmempartner' => ['最難忘的戀愛對象', ['無', '同學', '同事', '朋友', '網友', '教會弟兄姊妹', '青梅竹馬', '偶然邂逅', '相親 / 介紹認識', '其他']],
        'cvmemtime' => ['最難忘的戀愛交往時間', ['無', '不到一個月', '1~3個月', '3~6個月', '6個月~1年', '1年~2年', '2年~3年', '3年以上', '保留']],
        'cvmembreak' => ['最難忘的戀愛分手原因', ['無', '我們沒有分手', '個性不合', '信仰不合', '親友反對', '我找到更好的', '對方變心了', '時間久了自然就淡了', '搬家 / 出國 / 當兵', '其他外在因素', '我也不知道為什麼', '其他', '保留']],
        'cvfeelld' => ['對於遠距離戀愛的感覺', self::FEEL],
        'cvfeelweb' => ['對於網路戀愛的感覺', self::FEEL],
        'cvfeelsister' => ['對於與非基督徒交往的感覺', self::FEEL],
        'cvfeelhomo' => ['對於姊弟戀的感覺', self::FEEL],
        'cvfeelbreak' => ['對於分手的感覺', ['不確定', '不合則分，沒什麼大不了', '分手是愛情必經的段落', '不喜歡分手，但是也不會勉強跟不愛的人在一起', '很害怕分手，最好永遠不要發生', '若分手了也是神的心意', '保留']],
        'cvhopeway' => ['希望的戀愛方式', ['不確定', '細水長流的愛情', '不在乎天長地久，只在乎曾經擁有', '合則來不合則去', '如膠似漆黏在一起', '平凡普通、但專一幸福的愛情', '只要是合神心意就願意順服', '保留']],
    ];

    // 畫面上的順序（照舊站 profile3.php）：文字題「最難忘的原因」接在分手原因後面、「對愛情的期許」在最後
    public const ORDER = ['cvcurrent', 'cvpast', 'cvmempartner', 'cvmemtime', 'cvmembreak', 'cvmemreason',
        'cvfeelld', 'cvfeelweb', 'cvfeelsister', 'cvfeelhomo', 'cvfeelbreak', 'cvhopeway', 'cvnote'];

    // 文字題（舊站也是非必填；舊站沒有字數上限，新版 300／500 字，記在 docs #38）
    public const TEXTS = [
        'cvmemreason' => ['最難忘的原因', 300],
        'cvnote' => ['對愛情的期許', 500],
    ];

    // 會員檔案上「我的想法」「最難忘的一段」兩張小卡用的短標題（填寫頁照舊用 QUESTIONS 的完整題目）
    private const THOUGHTS = ['cvfeelld' => '遠距離戀愛', 'cvfeelweb' => '網路戀愛', 'cvfeelhomo' => '姊弟戀', 'cvfeelsister' => '與非基督徒交往', 'cvfeelbreak' => '分手'];

    private const MEMORY = ['cvmempartner' => '對象', 'cvmemtime' => '交往時間', 'cvmembreak' => '分手原因'];

    // 會員檔案上怎麼排（2027-01-01 熊叔叔選的版面）：膠囊 → 期許 → 我的想法 → 最難忘的一段。
    // 沒填、「保留」、「無」都不顯示；整張卡沒有東西就不出現；全部都不顯示時回空陣列（畫面當作沒填）。
    public static function display(?array $answers): array
    {
        $get = function (string $k) use ($answers): string {
            $a = trim((string) ($answers[$k] ?? ''));

            return in_array($a, ['保留', '無'], true) ? '' : $a;
        };
        $pick = fn (array $labels): array => array_filter(array_combine(array_values($labels), array_map($get, array_keys($labels))), fn ($a) => $a !== '');

        $view = [
            'facts' => $pick(['cvcurrent' => '目前的感情狀態', 'cvpast' => '戀愛經驗']),
            'note' => $get('cvnote'),
            'way' => $get('cvhopeway'),
            'thoughts' => $pick(self::THOUGHTS),
            'memory' => $pick(self::MEMORY),
            'reason' => $get('cvmemreason'),
        ];

        // 只有空字串、空陣列才算沒有東西（不能用 array_filter 的預設判斷：會員只填「0」會被當成空的）
        return array_filter($view, fn ($v) => $v !== '' && $v !== []) === [] ? [] : $view;
    }

    // 選擇題都答了才算「完成戀愛履歷建檔」（愛積點 +10）
    public static function isComplete(?array $answers): bool
    {
        foreach (array_keys(self::QUESTIONS) as $k) {
            if (($answers[$k] ?? '') === '') {
                return false;
            }
        }

        return true;
    }
}
