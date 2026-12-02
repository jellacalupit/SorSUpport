@props(['title', 'segments' => [], 'emptyMessage' => null])

@php
    $total = array_sum(array_column($segments, 'count'));
@endphp

<section
    {{ $attributes->class(['@container flex min-w-0 flex-col rounded-[20px] border border-border bg-white p-3 shadow-sm']) }}
    x-data="{ activeSegment: null }"
    x-on:donut-segment-enter="activeSegment = $event.detail"
    x-on:donut-segment-leave="activeSegment = null"
>
    <h3 class="font-display text-sm font-bold text-foreground">{{ $title }}</h3>
    @if ($total === 0 && $emptyMessage)
        <p class="mt-1 text-xs text-muted-foreground">{{ $emptyMessage }}</p>
    @endif
    <div class="mx-auto mt-2 grid w-full max-w-sm flex-1 content-center items-center justify-items-center gap-2 @min-[12rem]:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] @min-[12rem]:gap-3">
        <div class="relative aspect-square w-full max-w-20 @min-[12rem]:max-w-36">
            <x-donut-ring :segments="$segments" :stroke-width="13" />
            <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                <span class="text-lg font-bold leading-none tabular-nums text-foreground" x-text="activeSegment?.count ?? {{ $total }}">{{ $total }}</span>
                <span class="text-[10px] text-muted-foreground">Tickets</span>
            </div>
        </div>
        <ul class="grid w-full min-w-0 gap-y-1 text-[11px] leading-tight text-foreground">
            @foreach ($segments as $segment)
                <li class="grid grid-cols-[0.5rem_minmax(0,1fr)_auto] items-baseline gap-x-1.5" data-label="{{ $segment['label'] }}"
                    x-bind:class="{ 'font-semibold': activeSegment?.label === $el.dataset.label }">
                    <span class="size-2 self-center rounded-full" style="background-color: {{ $segment['color'] }};"></span>
                    <span>{{ $segment['label'] }}</span>
                    <span class="text-right font-semibold tabular-nums">{{ $segment['count'] }}</span>
                </li>
            @endforeach
        </ul>
    </div>
</section>
