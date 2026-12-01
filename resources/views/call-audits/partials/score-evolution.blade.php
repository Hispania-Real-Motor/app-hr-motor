@php
    $months = $scoreEvolution['months'];
    $chartLeft = 54;
    $chartRight = 880;
    $chartTop = 22;
    $chartBottom = 218;
    $chartWidth = $chartRight - $chartLeft;
    $chartHeight = $chartBottom - $chartTop;
    $monthX = static fn (int $index): float => $chartLeft + ($chartWidth * $index / max(1, count($months) - 1));
    $valueY = static fn (?float $value): ?float => $value === null
        ? null
        : $chartBottom - ($chartHeight * max(0, min(10, $value)) / 10);
    $series = [
        [
            'key' => 'target',
            'label' => 'Objetivo',
            'color' => '#64748b',
            'dash' => '7 6',
            'points' => $scoreEvolution['target'],
        ],
        [
            'key' => 'national',
            'label' => $scoreEvolution['national_label'],
            'color' => '#2563eb',
            'dash' => null,
            'points' => $scoreEvolution['national'],
        ],
    ];

    if ($scoreEvolution['selected_zone'] !== null) {
        $series[] = [
            'key' => 'selected-zone',
            'label' => $scoreEvolution['selected_zone_name'],
            'color' => '#e51f2a',
            'dash' => null,
            'points' => $scoreEvolution['selected_zone'],
        ];
    }

    $buildSegments = static function (array $points) use ($monthX, $valueY): array {
        $segments = [];
        $current = [];

        foreach ($points as $index => $point) {
            $y = $valueY($point['value']);

            if ($y === null) {
                if ($current !== []) {
                    $segments[] = $current;
                    $current = [];
                }

                continue;
            }

            $current[] = [$monthX($index), $y];
        }

        if ($current !== []) {
            $segments[] = $current;
        }

        return $segments;
    };

    $formatTooltip = static function (string $label, array $month, array $point): string {
        if ($label === 'Objetivo') {
            return $month['label'] . ' · Objetivo: 8,5/10';
        }

        $countLabel = (int) $point['count'] === 1 ? 'auditoría computable' : 'auditorías computables';

        return $month['label'] . ' · ' . ($month['in_progress'] ? 'Media provisional · ' : '') . $label . ': '
            . ($point['value'] === null ? 'Sin datos' : number_format((float) $point['value'], 1, ',', '.') . '/10')
            . ($point['value'] === null ? '' : ' · ' . $point['count'] . ' ' . $countLabel);
    };
@endphp

<section data-call-audits-evolution aria-labelledby="call-audits-evolution-title" class="mt-6 rounded-3xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 id="call-audits-evolution-title" class="text-xl font-bold text-brand-secondary">Evolución de la nota media</h2>
            <p class="mt-1 text-sm text-gray-500">Últimos seis meses naturales · el mes actual aparece como «En curso».</p>
        </div>
    </div>

    @if (count($months) === 0)
        <p class="mt-5 rounded-xl bg-slate-50 px-4 py-6 text-center text-sm text-gray-500">No hay datos disponibles para mostrar la evolución.</p>
    @else
        <div class="relative mt-5" data-call-audits-evolution-chart>
            <div class="pointer-events-none absolute inset-0 hidden items-start justify-center rounded-2xl bg-white/80 pt-16" data-call-audits-evolution-loading aria-hidden="true">
                <span class="call-audit-chart-skeleton h-3 w-40"></span>
            </div>
            <div class="overflow-x-auto pb-1">
                <svg class="block h-[280px] min-w-[640px] w-full" viewBox="0 0 940 280" role="img" aria-labelledby="call-audits-evolution-title call-audits-evolution-description">
                    <desc id="call-audits-evolution-description">Gráfica mensual de notas medias sobre diez durante los últimos seis meses.</desc>
                    @foreach ([0, 2.5, 5, 7.5, 10] as $gridValue)
                        @php $gridY = $valueY((float) $gridValue); @endphp
                        <line x1="{{ $chartLeft }}" y1="{{ $gridY }}" x2="{{ $chartRight }}" y2="{{ $gridY }}" stroke="#e5e7eb" stroke-width="1" />
                        <text x="{{ $chartLeft - 12 }}" y="{{ $gridY + 4 }}" text-anchor="end" class="fill-gray-400 text-[11px]">{{ str_replace('.', ',', (string) $gridValue) }}</text>
                    @endforeach
                    <line x1="{{ $chartLeft }}" y1="{{ $chartTop }}" x2="{{ $chartLeft }}" y2="{{ $chartBottom }}" stroke="#cbd5e1" stroke-width="1" />
                    <line x1="{{ $chartLeft }}" y1="{{ $chartBottom }}" x2="{{ $chartRight }}" y2="{{ $chartBottom }}" stroke="#cbd5e1" stroke-width="1" />

                    @foreach ($series as $chartSeries)
                        @foreach ($buildSegments($chartSeries['points']) as $segment)
                            @php
                                $path = collect($segment)->map(fn (array $point, int $index): string => ($index === 0 ? 'M ' : 'L ') . number_format($point[0], 2, '.', '') . ' ' . number_format($point[1], 2, '.', ''))->implode(' ');
                            @endphp
                            <path d="{{ $path }}" fill="none" stroke="{{ $chartSeries['color'] }}" stroke-width="{{ $chartSeries['key'] === 'target' ? '1.8' : '2.6' }}" @if ($chartSeries['dash']) stroke-dasharray="{{ $chartSeries['dash'] }}" @endif stroke-linecap="round" stroke-linejoin="round" />
                        @endforeach
                        @if ($chartSeries['key'] !== 'target')
                            @foreach ($chartSeries['points'] as $index => $point)
                                @if ($point['value'] !== null)
                                    @php
                                        $isCurrentMonthPoint = $months[$index]['in_progress'];
                                        $pointColor = $isCurrentMonthPoint ? '#16a34a' : $chartSeries['color'];
                                    @endphp
                                    <circle cx="{{ $monthX($index) }}" cy="{{ $valueY((float) $point['value']) }}" r="4" fill="{{ $pointColor }}">
                                        <title>{{ $formatTooltip($chartSeries['label'], $months[$index], $point) }}</title>
                                    </circle>
                                @endif
                            @endforeach
                        @endif
                    @endforeach

                    @foreach ($months as $index => $month)
                        <text x="{{ $monthX($index) }}" y="{{ $chartBottom + 25 }}" text-anchor="{{ $index === 0 ? 'start' : ($index === count($months) - 1 ? 'end' : 'middle') }}" class="fill-gray-500 text-[11px]">
                            {{ $month['label'] }}{{ $month['in_progress'] ? ' · En curso' : '' }}
                        </text>
                    @endforeach
                </svg>
            </div>
            <div class="mt-3 flex flex-wrap gap-x-5 gap-y-2 text-xs text-gray-600" aria-label="Leyenda de la gráfica">
                @foreach ($series as $chartSeries)
                    <span class="inline-flex items-center gap-2">
                        <span class="h-0.5 w-6 rounded-full" style="background-color: {{ $chartSeries['color'] }}; @if ($chartSeries['dash']) background: repeating-linear-gradient(to right, {{ $chartSeries['color'] }} 0 7px, transparent 7px 13px); @endif" aria-hidden="true"></span>
                        <span>{{ $chartSeries['label'] }}</span>
                    </span>
                @endforeach
            </div>
        </div>
    @endif
</section>
