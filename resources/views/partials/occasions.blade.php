{{-- 特殊節日（設計稿 PageIndex OccasionBlock；Figma Index 6:6038 div.rec-events：圖示在上、兩行白字置中、右側時鐘浮水印）。
     $occasions 由 HomeController 給（App\Support\Occasions）。比 Figma 多「送份禮物」連結、照日期排序（票 1221430262843042）。 --}}
@if (! empty($occasions))
    <section aria-labelledby="occasion-title" class="card occasions">
        <h2 id="occasion-title">特殊節日</h2>
        <ul class="occasion-list">
            @foreach ($occasions as $o)
                <li class="occasion-item occasion-{{ $o['type'] }}">
                    @if ($o['type'] === 'birthday')
                        <img class="occasion-icon" src="{{ asset('images/brand/cake.svg') }}?v={{ $appVersion }}" alt="" width="40" height="40">
                        <p><span class="occasion-line">你的好友 @include('partials.member-name', ['u' => $o['friend']])</span>
                            <span class="occasion-line occasion-keep">生日快到了！</span>
                            <a href="{{ route('gifts.create', $o['friend']) }}">送份禮物<span class="visually-hidden">給 {{ $o['friend']->name }}</span></a></p>
                    @else
                        <img class="occasion-icon" src="{{ asset('images/brand/fireworks.svg') }}?v={{ $appVersion }}" alt="" width="40" height="40">
                        <p><span class="occasion-line">慶祝與 @include('partials.member-name', ['u' => $o['friend']])</span>
                            <span class="occasion-line occasion-keep">好友紀念{{ $o['years'] }}週年！</span></p>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endif
