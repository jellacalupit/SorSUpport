@props(['segments' => [], 'strokeWidth' => 12])

@php
    $radius = 38;
    $tipRadius = $strokeWidth / 2;
    $outer = $radius + $tipRadius;
    $inner = $radius - $tipRadius;
    $total = array_sum(array_column($segments, 'count'));

    // Align the tip of each shared semicircle with the end angle of its slice.
    $tipAngle = asin($tipRadius / $radius);
    $pointAt = static function (float $fraction, float $distance) use ($tipAngle): string {
        $angle = $fraction * 2 * pi() - $tipAngle;
        return (50 - $distance * sin($angle)).' '.(50 - $distance * cos($angle));
    };

    $countSoFar = 0;
    $delay = 0;
@endphp

<span {{ $attributes->class(['relative block h-full w-full']) }}>
    <svg viewBox="0 0 100 100" class="h-full w-full" aria-hidden="true">
        @if ($total == 0)
            <circle cx="50" cy="50" r="{{ $radius }}" fill="none" stroke="#eef2f7" stroke-width="{{ $strokeWidth }}" />
        @endif
        @foreach ($segments as $segment)
            @continue($segment['count'] <= 0)
            @php
                $start = $countSoFar / $total;
                $countSoFar += $segment['count'];
                $end = $countSoFar / $total;
                $large = $end - $start > 0.5 ? 1 : 0;
                $duration = max(35, (int) round(($end - $start) * 320));
            @endphp
            <g data-donut-segment
                data-label="{{ $segment['label'] }}" data-count="{{ $segment['count'] }}"
                data-percentage="{{ round(100 * $segment['count'] / $total) }}"
                class="dashboard-donut-segment-reveal cursor-default transition-opacity hover:opacity-80"
                style="--donut-delay: {{ $delay }}ms; --donut-duration: {{ $duration }}ms;"
                x-on:mouseenter="$dispatch('donut-segment-enter', { label: $el.dataset.label, count: Number($el.dataset.count), percentage: Number($el.dataset.percentage) })"
                x-on:mouseleave="$dispatch('donut-segment-leave')">
                @if ($segment['count'] == $total)
                    <circle cx="50" cy="50" r="{{ $radius }}" fill="none" stroke="{{ $segment['color'] }}" stroke-width="{{ $strokeWidth }}" />
                @else
                    {{-- Adjacent slices trace the same curved boundary in opposite directions. --}}
                    <path fill="{{ $segment['color'] }}" d="
                        M {{ $pointAt($start, $outer) }}
                        A {{ $outer }} {{ $outer }} 0 {{ $large }} 0 {{ $pointAt($end, $outer) }}
                        A {{ $tipRadius }} {{ $tipRadius }} 0 0 0 {{ $pointAt($end, $inner) }}
                        A {{ $inner }} {{ $inner }} 0 {{ $large }} 1 {{ $pointAt($start, $inner) }}
                        A {{ $tipRadius }} {{ $tipRadius }} 0 0 1 {{ $pointAt($start, $outer) }} Z" />
                @endif
            </g>
            @php $delay += $duration; @endphp
        @endforeach
    </svg>
</span>
