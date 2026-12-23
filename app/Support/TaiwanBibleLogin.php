<?php

namespace App\Support;

use App\Http\Middleware\LogoutNotInvited;
use App\Models\User;
use App\Notifications\TaiwanBibleLinked;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/**
 * 台灣聖經網 → 愛諾園 單一登入（D-10，熊叔叔 2026-12-12 TG 甲「新版也要做台灣聖經網登入」）。
 * 照舊站 h2019/tbt_auth.php（1.3.28 上線、1.3.32 改收 POST）同一套：同一把密鑰、同一個 token 格式，台灣聖經網不用改。
 *
 * token = base64url(payload) . "." . base64url(HMAC-SHA256(key, base64url(payload)))
 * payload（JSON）= {"v":1,"aud":"loveuno","u":"台灣聖經網 Username","e":"email","t":unix 秒,"n":"32 個小寫十六進位字"}
 *
 * 檢查順序（任何一步不過：不登入、導首頁，log 只記錯誤種類，不記 token、不記 u、不記 email）：
 *   ① 功能開關：沒設密鑰（LOVEUNO_TBT_KEY）或格式不對 → 關閉（資料表沒建好也關，但要簽章對了才查表：小布審 1b200e4 ②）
 *   ② 格式：字串、≤ 2048 字、正好一個點、兩段都是 base64url（不收補位）
 *   ③ 簽章：hash_equals
 *   ④ v === 1、aud === "loveuno"
 *   ⑤ |現在 − t| ≤ 120 秒
 *   ⑥ n 沒用過（taiwanbible_nonces，記 10 分鐘）
 *   ⑦ 才看 u：
 *      - 已綁定 → 直接登入綁定的會員（停權、刪除、公測名單外、管理員不登入），完全不看 e
 *      - 未綁定 → 不登入；u 放 session（5 分鐘＋一次性綁定碼 k），導綁定頁；
 *        會員在綁定頁勾確認、用愛諾園帳密登入成功那一刻（LoginController 帶同一個 k）才綁，其他地方登入不綁（防登入 CSRF）；
 *        綁好寄信到愛諾園信箱（附解除方式）。e 不存、不預填（小布審 1b200e4 ①：e 是台灣聖經網的信箱，不一定是愛諾園的）
 */
class TaiwanBibleLogin
{
    public const MAX_LEN = 2048;

    public const SKEW = 120;

    public const NONCE_TTL = 600;

    public const PENDING_TTL = 300;

    public const U_MAXLEN = 64;

    public const SESSION_KEY = 'tbt_pending';

    public static function log(string $kind): void
    {
        Log::info('[tbt] ' . $kind);
    }

    /** 密鑰（binary 32 bytes）；沒設或格式不對回 '' */
    public static function key(): string
    {
        $hex = trim((string) config('loveuno.taiwanbible_key', ''));
        if ($hex === '') {
            return '';
        }
        if (! preg_match('/^[0-9a-fA-F]{64}$/', $hex)) {
            self::log('key_bad_format');

            return '';
        }

        return hex2bin($hex);
    }

    public static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** 嚴格解碼：只收 base64url 字元、不收補位，解不出來回 false */
    public static function b64urlDecode($s): string|false
    {
        if (! is_string($s) || $s === '' || ! preg_match('/^[A-Za-z0-9_-]+$/', $s) || strlen($s) % 4 === 1) {
            return false;
        }
        $pad = strlen($s) % 4;

        return base64_decode(strtr($s, '-_', '+/') . ($pad ? str_repeat('=', 4 - $pad) : ''), true);
    }

    /** 產 token（測試用；正式只有台灣聖經網產） */
    public static function makeToken(string $key, array $payload): string
    {
        $p64 = self::b64urlEncode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $p64 . '.' . self::b64urlEncode(hash_hmac('sha256', $p64, $key, true));
    }

    /**
     * 不碰資料庫的部分：格式 → 簽章 → v／aud → 時間。
     *
     * @return array{ok: bool, p?: array, err?: string}
     */
    public static function verify($token, string $key, int $now): array
    {
        if (! is_string($token) || $token === '' || strlen($token) > self::MAX_LEN || substr_count($token, '.') !== 1) {
            return ['ok' => false, 'err' => 'format'];
        }
        [$p64, $s64] = explode('.', $token, 2);
        $sig = self::b64urlDecode($s64);
        $json = self::b64urlDecode($p64);
        if ($sig === false || $json === false || strlen($sig) !== 32) {
            return ['ok' => false, 'err' => 'format'];
        }
        if (strlen($key) !== 32 || ! hash_equals(hash_hmac('sha256', $p64, $key, true), $sig)) {
            return ['ok' => false, 'err' => 'sig'];
        }
        $p = json_decode($json, true, 4);
        if (! is_array($p)) {
            return ['ok' => false, 'err' => 'payload'];
        }
        if (($p['v'] ?? null) !== 1 || ($p['aud'] ?? null) !== 'loveuno') {
            return ['ok' => false, 'err' => 'v_aud'];
        }
        if (! isset($p['t']) || ! is_int($p['t']) || abs($now - $p['t']) > self::SKEW) {
            return ['ok' => false, 'err' => 'time'];
        }

        return ['ok' => true, 'p' => $p];
    }

    public static function uOk($u): bool
    {
        return is_string($u) && $u !== '' && mb_check_encoding($u, 'UTF-8') && mb_strlen($u, 'UTF-8') <= self::U_MAXLEN
            && ! preg_match('/[\x00-\x1F\x7F]/', $u) && trim($u) === $u;
    }

    public static function tablesReady(): bool
    {
        return Schema::hasTable('taiwanbible_links') && Schema::hasTable('taiwanbible_nonces');
    }

    /** 記下 n；已經用過回 false。順便清掉 10 分鐘前的 */
    public static function useNonce(string $n, int $now): bool
    {
        DB::table('taiwanbible_nonces')->where('used_at', '<', $now - self::NONCE_TTL)->delete();
        try {
            DB::table('taiwanbible_nonces')->insert(['n' => $n, 'used_at' => $now]);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000' || (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * 可以用台灣聖經網登入／綁定的會員：沒停權、沒刪除、公測名單內（跟 LoginController 同一套）。
     * 管理員先排除（小布審 1b200e4 ⑤ 保守預設：台灣聖經網帳號被盜不會變成愛諾園後台；待熊叔叔確認，Asana 1221669085945998）
     */
    public static function userOk(?User $user): bool
    {
        return $user !== null && $user->suspended_at === null && $user->deleted_at === null
            && ! $user->is_admin && ! $user->is_super_admin && ! LogoutNotInvited::blocks($user);
    }

    /**
     * 主流程。回 ['login' => User] 要登入、['pending' => true] 要導綁定頁、['home' => true] 其他（失敗）。
     * 寫 session 的事交給呼叫端（controller），這裡只回結果，方便測試。
     */
    public static function process($token, ?int $now = null): array
    {
        $now ??= time();
        try {
            $key = self::key();
            if ($key === '') {
                self::log('disabled_no_key');

                return ['home' => true];
            }
            $v = self::verify($token, $key, $now);
            if (! $v['ok']) {
                self::log('reject_' . $v['err']);

                return ['home' => true];
            }
            if (! self::tablesReady()) { // 驗過簽章才查表：亂送的請求不會打到資料庫（小布審 1b200e4 ②）
                self::log('disabled_no_table');

                return ['home' => true];
            }
            $p = $v['p'];
            if (! isset($p['n']) || ! is_string($p['n']) || ! preg_match('/^[0-9a-f]{32}$/', $p['n'])) {
                self::log('reject_nonce_format');

                return ['home' => true];
            }
            if (! self::useNonce($p['n'], $now)) {
                self::log('reject_replay');

                return ['home' => true];
            }
            $u = $p['u'] ?? null;
            if (! self::uOk($u)) {
                self::log('reject_u');

                return ['home' => true];
            }
            $link = DB::table('taiwanbible_links')->where('u', $u)->first();
            if ($link) {
                $user = User::find($link->user_id);
                if (! self::userOk($user)) {
                    self::log('linked_status_not_ok');

                    return ['home' => true];
                }
                return ['login' => $user, 'u' => $u]; // 真的登入時 controller 才 markLogin（已登入別人時不登入、不記）
            }
            session()->put(self::SESSION_KEY, ['u' => $u, 'exp' => $now + self::PENDING_TTL, 'k' => bin2hex(random_bytes(16))]);
            self::log('pending_bind');

            return ['pending' => true];
        } catch (\Throwable $ex) {
            self::log('internal_error ' . get_class($ex));

            return ['home' => true];
        }
    }

    /** 用台灣聖經網登入成功：記最後登入時間＋log */
    public static function markLogin(string $u, User $user): void
    {
        DB::table('taiwanbible_links')->where('u', $u)->update(['last_login_at' => now()]);
        self::log('login user#' . (int) $user->id);
    }

    /** session 裡還有效的待綁定資料（過期的順手清掉） */
    public static function pending(?int $now = null): ?array
    {
        $now ??= time();
        $p = session(self::SESSION_KEY);
        if (! is_array($p) || ! isset($p['u'], $p['exp'], $p['k']) || ! self::uOk($p['u']) || (int) $p['exp'] < $now
            || ! is_string($p['k']) || ! preg_match('/^[0-9a-f]{32}$/', $p['k'])) {
            session()->forget(self::SESSION_KEY);

            return null;
        }

        return $p;
    }

    /**
     * LoginController 登入成功後呼叫：session 有待綁定的 u（沒過期），而且 $k（綁定頁表單帶來、會員有勾確認）
     * 跟 session 裡的一次性綁定碼一樣，才綁到這位會員。不管結果都清掉待綁定。
     * 一般登入（沒帶 k）→ 不綁、回 ''。回給會員看的一句話（純文字），沒事回 ''。
     */
    public static function bindPending(User $user, $k, ?int $now = null): string
    {
        $had = session()->has(self::SESSION_KEY);
        $p = self::pending($now);
        session()->forget(self::SESSION_KEY);
        if ($p === null) {
            return ($had && is_string($k)) ? '台灣聖經網帳號綁定已逾時，沒有綁定；請從台灣聖經網重新連過來。' : '';
        }
        if (! is_string($k) || ! hash_equals($p['k'], $k)) {
            self::log('bind_not_confirmed');

            return '';
        }
        try {
            if (! self::tablesReady()) {
                self::log('bind_no_table');

                return '';
            }
            if (! self::userOk($user)) {
                self::log('bind_status_not_ok');

                return '';
            }
            if (config('loveuno.beta_readonly')) { // 公測唯讀：解除綁定被擋，綁定也不寫（小雙審 1b200e4 ③）
                self::log('bind_beta_readonly');

                return \App\Http\Middleware\BetaReadonly::MESSAGE;
            }
            $byU = DB::table('taiwanbible_links')->where('u', $p['u'])->first();
            if ($byU) {
                if ((int) $byU->user_id === (int) $user->id) {
                    return '您的台灣聖經網帳號已經綁定這個愛諾園帳號。';
                }
                self::log('bind_u_taken');

                return '這個台灣聖經網帳號已經綁定另一個愛諾園帳號，這次沒有綁定。如有問題請與我們聯絡。';
            }
            if (DB::table('taiwanbible_links')->where('user_id', $user->id)->exists()) {
                self::log('bind_user_taken');

                return '您的愛諾園帳號已經綁定另一個台灣聖經網帳號，這次沒有綁定；要換的話請先到「帳號管理」解除綁定。';
            }
            try {
                DB::table('taiwanbible_links')->insert(['u' => $p['u'], 'user_id' => $user->id, 'created_at' => now()]);
            } catch (QueryException $e) {
                if ((string) $e->getCode() === '23000') { // 同時有人綁走
                    self::log('bind_race');

                    return '這個台灣聖經網帳號已經綁定另一個愛諾園帳號，這次沒有綁定。如有問題請與我們聯絡。';
                }
                throw $e;
            }
            self::log('bind user#' . (int) $user->id);
            try { // 寄到愛諾園信箱：萬一不是本人綁的，本人才知道、可以解除（小布審 1b200e4 ①）。寄不出去不影響綁定
                Notification::route('mail', $user->email)->notify(new TaiwanBibleLinked((string) $user->name, (string) $p['u']));
            } catch (\Throwable $ex) {
                self::log('bind_mail_error ' . get_class($ex));
            }

            return '已綁定台灣聖經網帳號，下次從台灣聖經網連過來會直接登入。確認信已寄到您的愛諾園信箱。';
        } catch (\Throwable $ex) {
            self::log('bind_internal_error ' . get_class($ex));

            return '';
        }
    }

    /** 這位會員綁定的資料（沒綁或表沒建回 null） */
    public static function linkOf(User $user): ?object
    {
        if (! self::tablesReady()) {
            return null;
        }

        return DB::table('taiwanbible_links')->where('user_id', $user->id)->first(['u', 'created_at', 'last_login_at']);
    }

    /** 解除綁定；回刪掉幾筆 */
    public static function unlink(User $user): int
    {
        if (! self::tablesReady()) {
            return 0;
        }
        $n = DB::table('taiwanbible_links')->where('user_id', $user->id)->delete();
        self::log('unlink user#' . (int) $user->id . ' rows=' . $n);

        return $n;
    }
}
