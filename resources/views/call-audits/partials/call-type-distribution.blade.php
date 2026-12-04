@php
    $callTypeColors = [
        'Venta' => '#A8DCCB',
        'Venta con cambio' => '#8FD9D1',
        'Tasación' => '#A9D6F5',
        'Financiación' => '#C6B8E9',
        'Garantía' => '#F4D79B',
        'Postventa' => '#F6B89C',
        'Seguimiento' => '#E7A8C4',
        'Otro' => '#AAB7C4',
        'Sin clasificar' => '#D9E1E8',
    ];
    $callTypeTotal = collect($callTypeDistribution)->sum('count');
    $callTypeLinkQuery = $zoneQuery ?? [];
    $callTypeGradient = '';
    $callTypeOffset = 0;
    foreach ($callTypeDistribution as $callType) {
        $nextOffset = $callTypeOffset + $callType['percentage'];
        $callTypeGradient .= ($callTypeColors[$callType['label']] ?? '#AAB7C4') . ' ' . $callTypeOffset . '% ' . $nextOffset . '%, ';
        $callTypeOffset = $nextOffset;
    }
    $callTypeGradient = rtrim($callTypeGradient, ', ');
    $callTypeSeparators = [];
    $callTypeSlices = [];
    $separatorOffset = 0;
    $callTypePoint = static function (float $angle): array {
        $radians = deg2rad($angle - 90);

        return [
            'x' => 125 + (125 * cos($radians)),
            'y' => 125 + (125 * sin($radians)),
        ];
    };
    foreach ($callTypeDistribution as $index => $callType) {
        $sliceStart = $separatorOffset;
        $separatorOffset += $callType['percentage'];
        $sliceEnd = $separatorOffset;
        $startPoint = $callTypePoint($sliceStart * 3.6);
        $endPoint = $callTypePoint($sliceEnd * 3.6);
        $callTypeSlices[] = [
            'path' => sprintf(
                'M 125 125 L %.3f %.3f A 125 125 0 %d 1 %.3f %.3f Z',
                $startPoint['x'],
                $startPoint['y'],
                $callType['percentage'] > 50 ? 1 : 0,
                $endPoint['x'],
                $endPoint['y'],
            ),
            'label' => $callType['label'],
            'count' => $callType['count'],
            'percentage' => $callType['percentage'],
            'is_full' => count($callTypeDistribution) === 1,
        ];

        if ($index < count($callTypeDistribution) - 1) {
            $callTypeSeparators[] = $callTypePoint($separatorOffset * 3.6);
        }
    }
    if (count($callTypeDistribution) > 1) {
        $callTypeSeparators[] = $callTypePoint(360);
    }
@endphp

<section class="mt-6 rounded-3xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="call-audits-call-type-title">
    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 id="call-audits-call-type-title" class="text-xl font-bold text-brand-secondary">Llamadas por tipo</h2>
            <p class="mt-1 text-sm text-gray-500">Distribución de las llamadas visibles por motivo de clasificación.</p>
        </div>
        @if ($callTypeTotal > 0)
            <p class="text-xs text-gray-500">{{ $callTypeTotal }} {{ $callTypeTotal === 1 ? 'llamada' : 'llamadas' }} en total</p>
        @endif
    </div>

    <div class="mt-5" data-call-audits-call-type-body data-call-audits-call-type-count="{{ count($callTypeDistribution) }}">
        @if ($callTypeTotal === 0)
            <p class="rounded-xl border border-dashed border-gray-200 bg-slate-50 px-4 py-6 text-center text-sm text-gray-500">No hay llamadas clasificadas para este ámbito.</p>
        @else
            <div class="grid items-center gap-6 md:grid-cols-[minmax(13rem,18rem)_minmax(0,1fr)]">
                <div x-data="callAuditTypePie()" class="call-audit-type-pie relative mx-auto aspect-square w-full max-w-[274px]" role="group" aria-label="Gráfica de tarta de llamadas por tipo">
                    <div class="call-audit-type-pie-surface" aria-hidden="true" style="background: conic-gradient({{ $callTypeGradient }});"></div>
                    <svg class="call-audit-type-pie-svg" viewBox="0 0 250 250">
                        @foreach ($callTypeSlices as $slice)
                            @php
                                $sliceLink = route('call-audits.index', array_merge($callTypeLinkQuery, ['call_type' => $slice['label'] ?? '']));
                            @endphp
                            @if ($slice['is_full'])
                                <a href="{{ $sliceLink }}" tabindex="0" class="call-audit-type-slice-link" data-call-audit-type-slice-link data-tooltip-label="{{ $slice['label'] }}" data-tooltip-count="{{ $slice['count'] }}" data-tooltip-percentage="{{ number_format($slice['percentage'], 1, ',', '.') }}%" x-on:mouseenter="showTooltip($event.currentTarget.dataset)" x-on:mouseleave="hideTooltip()" x-on:focus="showTooltip($event.currentTarget.dataset)" x-on:blur="hideTooltip()" aria-label="{{ $slice['label'] }}: {{ $slice['count'] }} llamadas, {{ number_format($slice['percentage'], 1, ',', '.') }}%">
                                    <circle class="call-audit-type-slice" cx="125" cy="125" r="125" fill="{{ $callTypeColors[$slice['label']] ?? '#AAB7C4' }}" pointer-events="all" />
                                </a>
                            @else
                                <a href="{{ $sliceLink }}" tabindex="0" class="call-audit-type-slice-link" data-call-audit-type-slice-link data-tooltip-label="{{ $slice['label'] }}" data-tooltip-count="{{ $slice['count'] }}" data-tooltip-percentage="{{ number_format($slice['percentage'], 1, ',', '.') }}%" x-on:mouseenter="showTooltip($event.currentTarget.dataset)" x-on:mouseleave="hideTooltip()" x-on:focus="showTooltip($event.currentTarget.dataset)" x-on:blur="hideTooltip()" aria-label="{{ $slice['label'] }}: {{ $slice['count'] }} llamadas, {{ number_format($slice['percentage'], 1, ',', '.') }}%">
                                    <path class="call-audit-type-slice" d="{{ $slice['path'] }}" fill="{{ $callTypeColors[$slice['label']] ?? '#AAB7C4' }}" pointer-events="all" />
                                </a>
                            @endif
                        @endforeach
                        @foreach ($callTypeSeparators as $separator)
                            <line class="pointer-events-none" x1="125" y1="125" x2="{{ number_format($separator['x'], 3, '.', '') }}" y2="{{ number_format($separator['y'], 3, '.', '') }}" stroke="white" stroke-width="2" vector-effect="non-scaling-stroke" />
                        @endforeach
                    </svg>
                    <div x-cloak x-show="tooltip.visible" class="pointer-events-none absolute left-1/2 top-1/2 z-10 min-w-[9rem] -translate-x-1/2 -translate-y-1/2 rounded-lg bg-brand-secondary px-3 py-2 text-center text-xs text-white shadow-lg" role="tooltip">
                        <span class="block font-semibold" x-text="tooltip.label"></span>
                        <span class="mt-0.5 block text-white/80" x-text="`${tooltip.count} ${tooltip.count === '1' ? 'llamada' : 'llamadas'} · ${tooltip.percentage}`"></span>
                    </div>
                    <span class="sr-only">{{ $callTypeTotal }} llamadas distribuidas por tipo.</span>
                </div>
                <div class="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                    @foreach ($callTypeDistribution as $callType)
                        <div class="flex items-start gap-2.5">
                            <span class="mt-1 h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $callTypeColors[$callType['label']] ?? '#AAB7C4' }}" aria-hidden="true"></span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-brand-secondary">{{ $callType['label'] }}</p>
                                <p class="text-xs tabular-nums text-gray-500">{{ $callType['count'] }} · {{ number_format($callType['percentage'], 1, ',', '.') }}%</p>
                                @if ($callType['label'] === 'Otro')
                                    <p class="mt-0.5 max-w-[28rem] text-xs leading-4 text-gray-600">Incluye llamadas fuera de las categorías principales y casos en los que no se pudo determinar el motivo.</p>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</section>
