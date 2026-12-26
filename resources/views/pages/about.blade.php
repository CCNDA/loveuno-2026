@extends('layouts.app')

@section('title', '關於愛諾園')
@section('main_class', 'wrap wrap-wide center-main page-card')

@section('content')
{{-- 內容照舊站 info/aboutus.php 原文（設計稿 PageAbout 也是同一段）；奉獻連結照舊站 devote.ccnda.org（現在轉到 www.ccnda.org/devote/online） --}}
<h1>關於愛諾園</h1>
{{-- 設計稿 122:10096：卡片最上面一張插圖（跟封面頁同一張） --}}
<div class="about-hero"><img src="{{ asset('images/welcome-hero.svg') }}" alt="" width="763" height="389"></div>
<div class="prose">
    <p>愛諾園是由中華基督教網路發展協會提供的基督徒網路交友服務。愛諾園代表著基督徒對於另一半的真愛與承諾。而 LoveUno 除了有愛諾的諧音外，單字 UNO 更在西班牙文中有著【唯一】的意思，代表了對於婚姻與伴侶的忠貞。</p>
    <p>台灣的單身人口逐年增加，教會裡也有許多單身的弟兄姊妹。很多人因著聖經的教導、也為了未來婚姻的幸福，盼望與同樣信主的異性交往，但現實生活圈中能遇到的單身基督徒實在不多，以致遲遲無法走進神所應許的婚姻。</p>
    <p>網路交友已經風行多年，我們也不時看到身邊的親友透過網路認識另一半；越來越多人願意用這個方式，認識可能成為終身伴侶的對象。</p>
    <p>然而，放眼觀看現今的各大交友網站，每每充斥著鼓勵同居、婚前性行為、同性戀等言論。而缺乏嚴格的會員控管機制也讓詐騙、劈腿、援交等狀況層出不窮。這讓非常多的基督徒弟兄姊妹對於網路交友只敢抱持觀望的態度，深怕受到傷害。有鑑於此，由中華基督教網路發展協會特別規劃了一個基督徒專屬的網路交友空間，透過各種會員認證與循序漸進的交友方法，期待幫助更多單身的基督徒找到人生中的另一半。</p>
    <p>愛諾園是個完全免費的網路服務。我們期待所有會員都能在一個安全與溫馨的環境認識異性朋友，讓神在我們彼此的身上做工，成就祂在每一位基督徒身上美好的旨意。</p>
</div>

<section aria-labelledby="donate-title" class="card donate">
    <h2 id="donate-title">奉獻</h2>
    <p>愛諾園所有的服務都是免費的，網站的營運費用都來自弟兄姊妹的自由奉獻。若您對社青以及兩性事工有負擔，歡迎奉獻給中華基督教網路發展協會，讓這個事工可以長久經營下去。</p>
    <p><a class="button pill-submit" href="{{ config('loveuno.links.devote') }}" rel="noopener">捐款奉獻<span class="visually-hidden">（到中華基督教網路發展協會的奉獻頁）</span></a></p>
</section>
@endsection
