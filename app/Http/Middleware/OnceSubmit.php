<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * 防重複送出（熊叔叔 12/11 TG「傳紙條 連續按到兩次沒做防呆」：同一則回覆存成兩則）。
 *
 * 同一個人（沒登入就用 session）在 $seconds 秒內，對同一個網址送出「一模一樣」的內容，
 * 只有第一次會真的處理；第二次直接帶回上一頁、說「已經送出了」，不會再存一次。
 *
 * - 用 Cache::add：資料庫快取是 INSERT，兩個請求同時到也只有一個拿得到（連按兩下就是同時到）。
 * - 只有成功轉址才留著；第一次失敗（驗證錯誤、4xx／5xx）或回的是頁面（確認頁）就馬上放掉，不會被誤擋。
 * - 只比對內容：內容不一樣（例如真的想再寫一張）不受影響。
 */
class OnceSubmit
{
    public function handle(Request $request, Closure $next, string $seconds = '10'): Response
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }

        $who = $request->user()?->getAuthIdentifier() ?? ('s:' . $request->session()->getId());
        $key = 'once-submit:' . sha1(implode('|', [$who, $request->path(), $this->fingerprint($request)]));

        if (! Cache::add($key, 1, (int) $seconds)) {
            return redirect()->back()->with('status', '剛剛已經送出了，不用再按一次。');
        }

        $response = $next($request);

        // 只有「存好了、轉址走」才算送出。回 2xx 頁面的（送禮第一步的確認頁）不算：
        // 不放掉的話，確認頁按「回去修改」再原樣送出，會被說成「已經送出了」，其實沒送（小布 12/11 審查）。
        $done = $response->isRedirection()
            && ! ($request->hasSession() && $request->session()->has('errors'));
        if (! $done) {
            Cache::forget($key);
        }

        return $response;
    }

    private function fingerprint(Request $request): string
    {
        // 只取文字欄位（input() 不含上傳檔；檔案下面另外用檔名＋大小比）。
        // 不能用 except()：它含 UploadedFile 物件，json_encode 失敗回 false → 每個請求指紋都一樣、全被擋（12/11 相簿測試抓到）
        $input = \Illuminate\Support\Arr::except($request->input(), ['_token', 'cf-turnstile-response']);
        $this->ksortDeep($input);
        $files = [];
        foreach ($request->allFiles() as $name => $file) {
            foreach (is_array($file) ? $file : [$file] as $i => $f) {
                if ($f instanceof UploadedFile) {
                    // 比內容不比檔名：iPhone 上傳的照片檔名常常都是 image.jpg（小布 12/11）
                    $path = $f->getRealPath();
                    $files[$name . '.' . $i] = ($path && is_file($path) ? sha1_file($path) : $f->getClientOriginalName()) . ':' . $f->getSize();
                }
            }
        }
        ksort($files);

        $json = json_encode([$input, $files], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return 'x:' . bin2hex(random_bytes(8)); // 編不出指紋就當成不同內容，寧可不擋也不要誤擋
        }

        return sha1($json);
    }

    private function ksortDeep(array &$a): void
    {
        ksort($a);
        foreach ($a as &$v) {
            if (is_array($v)) {
                $this->ksortDeep($v);
            }
        }
    }
}
