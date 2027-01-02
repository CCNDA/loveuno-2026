<!DOCTYPE html>
{{-- D-10：台灣聖經網用表單送過來時的中轉頁（TaiwanBibleController::hop）。沒有 session，所以不用 layouts.app。
     網址用固定路徑：台灣聖經網打的是 /index.php，route() 會變成 /index.php/auth/…。沒有 JavaScript 就自己按「繼續」。 --}}
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>正在前往愛諾園 | 愛諾園</title>
<link rel="stylesheet" href="/css/app.css?v={{ $appVersion }}">
</head>
<body class="auth">
<main class="auth-page">
<div class="auth-panel"><div class="auth-box">
<h1>正在前往愛諾園</h1>
<p class="auth-sub">沒有自動前往的話，請按「繼續」。</p>
<form method="POST" action="/auth/taiwanbible/enter" id="tbt-hop">
<input type="hidden" name="tbt" value="{{ $tbt }}">
<button type="submit" class="button auth-submit">繼續</button>
</form>
</div></div>
</main>
<script src="/js/tbt-hop.js?v={{ $appVersion }}"></script>
</body>
</html>
