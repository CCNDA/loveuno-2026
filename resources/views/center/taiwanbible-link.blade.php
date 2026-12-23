{{-- D-10 台灣聖經網登入：帳號管理頁的綁定狀態＋解除（照舊站 tbt_unlink.php） --}}
@php($tbtLink = \App\Support\TaiwanBibleLogin::linkOf($user))
@if ($tbtLink)
    <h2 id="tbt-title">台灣聖經網帳號</h2>
    <p>已綁定台灣聖經網帳號 <strong>{{ $tbtLink->u }}</strong>，從台灣聖經網連過來會直接登入。</p>
    <form method="POST" action="{{ route('taiwanbible.unlink') }}" class="inline-form">
        @csrf
        <button type="submit" class="button button-secondary">解除綁定</button>
    </form>
@endif
