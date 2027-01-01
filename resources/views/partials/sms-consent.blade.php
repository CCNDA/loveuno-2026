{{-- 美國、加拿大（+1）手機要先同意收簡訊才寄。預設不勾；因為別的欄位填錯退回這頁時也不幫忙勾回來（大沈 2027-01-01），每次都要本人自己勾。
     其他國碼不用勾，程式也不檢查、不記錄（App\Support\SmsConsent::needed）。
     放在同一個 form 裡、國碼下拉（name=phone_country）後面：選 +1 才顯示（app.css .sms-consent，不用 JS；舊瀏覽器一律顯示，標題有寫給誰勾）。
     回覆 STOP／HELP 要換成 AWS 免付費號碼才有用，現在的台灣簡訊沒有，所以先寫寄信（小秘 2027-01-01）；換的那天改回來。
     英文是給美加會員和電信審核看的。改文字要一起換 App\Support\SmsConsent::TEXT_VERSION。 --}}
<div class="sms-consent" role="group" aria-labelledby="sms-consent-title">
    <p id="sms-consent-title" class="sms-consent-title">美國、加拿大手機請先勾選 <span lang="en">(US and Canada numbers)</span></p>
    <div class="sms-consent-check">
        <input id="sms_consent" name="sms_consent" type="checkbox" value="1"
               aria-describedby="sms-consent-terms @error('sms_consent') sms_consent-error @enderror" @error('sms_consent') aria-invalid="true" @enderror>
        <label for="sms_consent">我同意愛諾園（中華基督教網路發展協會）用簡訊寄一次性認證碼到這支手機。<br>
            <span lang="en">I agree to receive a one-time verification code by SMS from LoveUno (Chinese Christian Network Development Association) at this number.</span></label>
    </div>
    @error('sms_consent')<p id="sms_consent-error" class="field-error">{{ $message }}</p>@enderror
    <div id="sms-consent-terms" class="hint">
        <p>每按一次「寄認證碼」寄一則，不會寄廣告。電信公司可能會收簡訊費和數據費。收不到簡訊，可以寫信到 {{ config('loveuno.contact_email') }}，我們會用人工幫您認證。要停止收簡訊，或需要幫忙，也請寫信到這個信箱。</p>
        <p lang="en">One message per verification request. No marketing messages. Message and data rates may apply. Members who cannot receive SMS can email {{ config('loveuno.contact_email') }}, and our staff will verify the number manually. To stop receiving messages or to get help, email {{ config('loveuno.contact_email') }}.</p>
    </div>
    <p class="hint">請看<a href="{{ route('terms') }}#sms" target="_blank" rel="noopener">服務條款 <span lang="en">(Terms)</span><span class="visually-hidden">（另開新分頁）</span></a>、<a href="{{ route('privacy') }}#sms" target="_blank" rel="noopener">隱私權政策 <span lang="en">(Privacy Policy)</span><span class="visually-hidden">（另開新分頁）</span></a>。</p>
</div>
