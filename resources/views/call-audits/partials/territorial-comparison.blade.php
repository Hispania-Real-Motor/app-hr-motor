<section data-call-audits-territorial aria-labelledby="call-audits-territorial-title" class="mt-6 overflow-hidden rounded-3xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 id="call-audits-territorial-title" class="text-xl font-bold text-brand-secondary">Comparativa territorial</h2>
            <p class="mt-1 text-sm text-gray-500">Nota media de las llamadas auditadas por zona.</p>
        </div>
    </div>

    <div data-call-audits-territorial-body data-call-audits-territorial-row-count="{{ count($territorialRows) }}" class="mt-4">
        @if ($territorialRows === [])
            <p class="rounded-xl bg-slate-50 px-4 py-6 text-center text-sm text-gray-500">No hay zonas disponibles para comparar.</p>
        @else
            <div class="mb-1 grid grid-cols-[minmax(6.75rem,10.5rem)_minmax(0,1fr)_5.5rem] items-end gap-3 text-[11px] font-semibold text-gray-400 sm:grid-cols-[11rem_minmax(0,1fr)_7rem]">
                <span></span>
                <div class="flex w-full justify-between"><span>0</span><span>5</span><span>10</span></div>
                <span class="text-right">Media</span>
            </div>
            <div>
                @foreach ($territorialRows as $row)
                    @php
                        $hasData = $row['average_score'] !== null;
                        $isSelected = $selectedZoneId !== null && (int) $selectedZoneId === $row['id'];
                        $barWidth = $hasData ? max(0.5, min(100, (float) $row['average_score'] * 10)) : 0;
                        $scoreLabel = $hasData ? number_format((float) $row['average_score'], 1, ',', '.') . '/10' : 'Sin datos';
                        $rowClasses = $selectedZoneId !== null && ! $isSelected ? 'opacity-75' : '';
                        $tooltip = 'Zona: ' . $row['name'] . ' · Nota media: ' . $scoreLabel . ' · Auditorías con nota: ' . $row['audit_count'];
                    @endphp
                    <div class="grid min-h-[52px] grid-cols-[minmax(6.75rem,10.5rem)_minmax(0,1fr)_5.5rem] items-center gap-3 py-1 transition-opacity {{ $rowClasses }} {{ $isSelected ? '-mx-5 px-5 bg-brand-primary/5 sm:-mx-6 sm:px-6' : '' }} sm:grid-cols-[11rem_minmax(0,1fr)_7rem]" title="{{ $tooltip }}">
                        <span class="text-sm text-brand-secondary {{ $isSelected ? 'font-semibold' : 'font-medium' }}" title="{{ $row['name'] }}">{{ $row['name'] }}</span>
                        <div class="h-2.5 overflow-hidden rounded-full bg-slate-100" role="img" aria-label="{{ $tooltip }}">
                            @if ($hasData)
                                <div class="h-full rounded-full bg-brand-primary transition-[width] duration-500 ease-out" style="width: {{ number_format($barWidth, 2, '.', '') }}%;"></div>
                            @endif
                        </div>
                        <div class="text-right">
                            <span class="block text-sm font-semibold tabular-nums text-brand-secondary">{{ $scoreLabel }}</span>
                            <span class="block text-[11px] text-gray-500">{{ $row['audit_count'] }} {{ $row['audit_count'] === 1 ? 'auditoría con nota' : 'auditorías con nota' }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</section>
