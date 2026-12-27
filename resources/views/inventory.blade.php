@php
    $t = fn (string $key, array $replace = []) => trans("minecraft-manager::strings.players.$key", $replace);
    $png = fn (string $data) => "data:image/png;base64,$data";
    $part = fn (string $name) => isset($parts[$name]) ? $png($parts[$name]) : null;
    $items = $details['items'];
    $slots = fn (string $group) => array_column($items[$group] ?? [], null, 'slot');
    // Armor has numbers up to Minecraft 1.21.4 and names since then.
    $armor = $slots('armor');
    $worn = ['head' => $armor['head'] ?? $armor[103] ?? null, 'chest' => $armor['chest'] ?? $armor[102] ?? null, 'legs' => $armor['legs'] ?? $armor[101] ?? null, 'feet' => $armor['feet'] ?? $armor[100] ?? null];
    $rows = fn (string $group, int $from, int $to) => array_map(fn (int $slot) => $slots($group)[$slot] ?? null, range($from, $to));
    $number = fn ($value) => $value === null ? '–' : (string) round($value / 2, 1);
    $dimension = str_replace('minecraft:', '', (string) $details['dimension']);
    $progress = max(0, min(1, (float) $details['progress'])) * 100;
@endphp
<div class="mm-inv" @if ($loading) wire:poll.3s="$refresh" @endif>
    <style>
        .mm-inv{container-type:inline-size;--ink:#404040;color:var(--ink);font-size:.8125rem;line-height:1.35}
        .mm-inv *{box-sizing:border-box}
        .mm-inv ul{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(9,var(--slot))}
        .mm-inv img{display:block;max-width:none;image-rendering:pixelated}
        .mm-box{--p:min(3px,calc(100cqw / 182));--slot:calc(18*var(--p));width:calc(180*var(--p));margin:var(--p) auto;padding:calc(8*var(--p));background:#c6c6c6;border:var(--p) solid;border-color:#fff #555 #555 #fff;outline:var(--p) solid #000}
        .mm-slot{position:relative;width:var(--slot);height:var(--slot);background:#8b8b8b;border:var(--p) solid;border-color:#373737 #fff #fff #373737}
        .mm-slot>img{width:100%;height:100%}
        .mm-slot[tabindex]:hover{outline:0}
        .mm-slot[tabindex]:is(:hover,:focus-visible)::after{content:"";position:absolute;inset:0;background:#ffffff80}
        .mm-slot[tabindex]:focus-visible{outline:2px solid #000;z-index:2}
        .mm-text{position:absolute;inset:0;display:grid;place-items:center;overflow:hidden;background:#6f6f6f;color:#fff;font-weight:600;font-size:calc(6.5*var(--p))}
        .mm-count{position:absolute;right:0;bottom:0;z-index:1;display:flex;color:#fff;font-weight:700;font-size:calc(7*var(--p));line-height:1;text-shadow:var(--p) var(--p) 0 #3f3f3f}
        .mm-count i{width:calc(6*var(--p));height:calc(8*var(--p));background-position:calc(var(--d)*-8*var(--p)) 0;background-size:calc(80*var(--p)) calc(8*var(--p));image-rendering:pixelated;filter:drop-shadow(var(--p) var(--p) 0 #3f3f3f)}
        .mm-tip{display:none;position:absolute;left:50%;bottom:calc(100% + 6px);transform:translateX(-50%);z-index:9;width:max-content;max-width:min(16rem,80cqw);padding:4px 8px;background:#100010f0;border:2px solid #2d0a63;color:#fff;overflow-wrap:anywhere;pointer-events:none}
        .mm-tip small{display:block;color:#a8a8a8}
        .mm-slot:is(:hover,:focus-visible) .mm-tip{display:block}
        .mm-nine>:is(:nth-child(9n+1),:nth-child(9n+2),:nth-child(9n+3)) .mm-tip,.mm-one .mm-tip{left:0;transform:none}
        .mm-nine>:is(:nth-child(9n+7),:nth-child(9n+8),:nth-child(9n)) .mm-tip{left:auto;right:0;transform:none}
        .mm-one:first-child>:first-child .mm-tip{bottom:auto;top:calc(100% + 6px)}
        .mm-top{display:flex;gap:calc(4*var(--p));margin-bottom:calc(4*var(--p))}
        .mm-inv .mm-one{grid-template-columns:var(--slot);align-self:end}
        .mm-figure{display:grid;place-items:center;width:calc(51*var(--p));height:calc(72*var(--p));background:#000;border:var(--p) solid;border-color:#373737 #fff #fff #373737}
        .mm-figure img{height:calc(64*var(--p))}
        .mm-facts{display:flex;flex-direction:column;gap:calc(4*var(--p));flex:1;min-width:0;margin:0;font-size:max(.625rem,calc(4.2*var(--p)));overflow-wrap:anywhere}
        .mm-facts dt,.mm-inv h4{font-weight:700}
        .mm-facts dd{margin:0}
        .mm-inv h4{margin:calc(4*var(--p)) 0 var(--p)}
        .mm-hud{display:grid;grid-template-columns:1fr 1fr;row-gap:calc(2*var(--p))}
        .mm-bar{display:flex;flex-wrap:wrap}
        .mm-bar.mm-right{flex-direction:row-reverse}
        .mm-bar span{position:relative;width:calc(8*var(--p));height:calc(9*var(--p))}
        .mm-bar :is(img,svg){position:absolute;top:0;left:0;width:calc(9*var(--p));height:calc(9*var(--p))}
        .mm-xp{position:relative;grid-column:1/-1;height:calc(5*var(--p));background:#1f2b1f 0 0/100% 100%;image-rendering:pixelated}
        .mm-xp b{position:absolute;inset:0;background:#80ff20 0 0/100% 100%;image-rendering:pixelated}
        .mm-level{grid-column:1/-1;display:flex;justify-content:center;height:calc(8*var(--p));margin-bottom:calc(-4*var(--p));z-index:1;color:#80ff20;font-weight:700;font-size:calc(8*var(--p));line-height:1;filter:drop-shadow(var(--p) 0 0 #000) drop-shadow(calc(-1*var(--p)) 0 0 #000) drop-shadow(0 var(--p) 0 #000) drop-shadow(0 calc(-1*var(--p)) 0 #000)}
        .mm-level i{width:calc(6*var(--p));height:calc(8*var(--p));background:#80ff20;-webkit-mask:var(--digits) calc(var(--d)*-8*var(--p)) 0/calc(80*var(--p)) calc(8*var(--p));mask:var(--digits) calc(var(--d)*-8*var(--p)) 0/calc(80*var(--p)) calc(8*var(--p));image-rendering:pixelated}
        .mm-gap{margin-top:calc(4*var(--p))!important}
    </style>
    @php
        $slot = function (?array $item, ?string $empty = null) use ($images, $part) {
            if (!$item) {
                return '<li class="mm-slot" aria-hidden="true">'.($empty ? '<img src="'.e($empty).'" alt="">' : '').'</li>';
            }
            $image = $images[$item['id']] ?? ['name' => $item['id'], 'image' => null];
            $count = $item['count'] <= 1 ? '' : (string) $item['count'];
            $digits = $part('digits');

            return '<li class="mm-slot" tabindex="0" aria-label="'.e($item['count'].'× '.$image['name']).'">'
                .($image['image'] ? '<img src="data:image/png;base64,'.e($image['image']).'" alt="">' : '<span class="mm-text" aria-hidden="true">'.e(mb_substr($image['name'], 0, 2)).'</span>')
                .($count === '' ? '' : '<span class="mm-count" aria-hidden="true">'.($digits
                    ? implode('', array_map(fn ($digit) => '<i style="--d:'.(int) $digit.';background-image:url('.e($digits).')"></i>', str_split($count))) : e($count)).'</span>')
                .'<span class="mm-tip" aria-hidden="true">'.e($image['name']).'<small>'.e($item['id']).'</small></span></li>';
        };
        // Own drawings if the pictures of the game are switched off or missing.
        $shapes = ['heart' => ['<path fill="#000" d="M1 0h3v1h1V0h3v1h1v4H8v1H7v1H6v1H5v1H4V8H3V7H2V6H1V5H0V1h1z"/><path fill="%s" d="M2 1h2v1h1V1h2v1h1v3H7v1H6v1H5v1H4V7H3V6H2V5H1V2h1z"/>', '#4a4a4a', '#e02020'],
            'food' => ['<path fill="#000" d="M1 0h4v1h1v1h1v3h1v1h1v3H6V8H5V7H2V6H1V5H0V1h1z"/><path fill="%s" d="M2 1h3v1h1v3h1v1h1v2H6V6H2V5H1V2h1z"/>', '#4a4a4a', '#b5713a']];
        $icon = fn (string $name, bool $half = false, bool $empty = false) => ($image = $part($name.($empty ? '_empty' : ($half ? '_half' : ''))))
            ? '<img src="'.e($image).'" alt="">'
            : '<svg viewBox="0 0 9 9" shape-rendering="crispEdges" aria-hidden="true"'.($half ? ' style="clip-path:inset(0 '.($name === 'food' ? '0 0 50%' : '50% 0 0').')"' : '').'>'
                .sprintf($shapes[$name][0], $shapes[$name][$empty ? 1 : 2]).'</svg>';
        $bar = fn (string $name, ?float $value) => implode('', array_map(fn (int $i) => '<span>'.$icon($name, empty: true)
            .($value > 2 * $i ? $icon($name, half: $value <= 2 * $i + 1) : '').'</span>', range(0, max(10, min(20, (int) ceil($value / 2))) - 1)));
    @endphp
    <div class="mm-box">
        <div class="mm-top">
            <ul class="mm-one" aria-label="{{ $t('items.armor') }}">
                @foreach ($worn as $place => $item) {!! $slot($item, $part($place)) !!} @endforeach
            </ul>
            <div class="mm-figure">
                @if ($figure ??= $parts['player'] ?? null)
                    <img src="{{ $png($figure) }}" alt="">
                @endif
            </div>
            <ul class="mm-one" aria-label="{{ $t('items.offhand') }}">{!! $slot($items['offhand'][0] ?? null, $part('offhand')) !!}</ul>
            <dl class="mm-facts">
                <div><dt>{{ $t('mode') }}</dt><dd>{{ $mode ?? '–' }}</dd></div>
                <div><dt>{{ $t('position') }}</dt><dd>{{ $details['position'] ? implode(' / ', $details['position']) : '–' }}<br>{{ str_contains($dimension, ':') ? $dimension : \Illuminate\Support\Str::headline($dimension) }}</dd></div>
            </dl>
        </div>
        <div class="mm-hud">
            <div class="mm-bar" role="img" title="{{ $t('health').': '.$number($details['health']) }}" aria-label="{{ $t('health').': '.$number($details['health']) }}">{!! $bar('heart', $details['health']) !!}</div>
            <div class="mm-bar mm-right" role="img" title="{{ $t('food').': '.$number($details['food']) }}" aria-label="{{ $t('food').': '.$number($details['food']) }}">{!! $bar('food', $details['food']) !!}</div>
            @if ($details['level'] > 0)
                <div class="mm-level" aria-hidden="true" @if ($part('digits')) style="--digits:url({{ $part('digits') }})" @endif>@if ($part('digits')) @foreach (str_split((string) (int) $details['level']) as $digit)<i style="--d:{{ $digit }}"></i>@endforeach @else{{ (int) $details['level'] }}@endif</div>
            @endif
            <div class="mm-xp" role="img" title="{{ $t('level').': '.($details['level'] ?? '–') }}" aria-label="{{ $t('level').': '.($details['level'] ?? '–') }}" @if ($part('xp_empty')) style="background-image:url({{ $part('xp_empty') }})" @endif>
                <b style="clip-path:inset(0 {{ round(100 - $progress, 1) }}% 0 0);@if ($part('xp')) background-image:url({{ $part('xp') }}) @endif"></b>
            </div>
        </div>
        <h4>{{ $t('items.inventory') }}</h4>
        <ul class="mm-nine">@foreach ($rows('inventory', 9, 35) as $item) {!! $slot($item) !!} @endforeach</ul>
        <ul class="mm-nine mm-gap" aria-label="{{ $t('items.hotbar') }}">@foreach ($rows('hotbar', 0, 8) as $item) {!! $slot($item) !!} @endforeach</ul>
        @if (isset($items['ender']))
            <h4>{{ $t('items.ender') }}</h4>
            <ul class="mm-nine">@foreach ($rows('ender', 0, 26) as $item) {!! $slot($item) !!} @endforeach</ul>
        @endif
        @if (isset($items['other']))
            <h4>{{ $t('items.other') }}</h4>
            <ul class="mm-nine">@foreach ($items['other'] as $item) {!! $slot($item) !!} @endforeach</ul>
        @endif
    </div>
    @if ($loading)
        <p role="status" class="fi-color-gray" style="color:var(--gray-500);text-align:center;margin-top:.5rem">{{ $t('loading_images') }}</p>
    @endif
</div>
