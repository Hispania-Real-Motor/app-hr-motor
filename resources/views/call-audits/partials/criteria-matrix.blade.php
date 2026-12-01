@php
    $matrixBlocks = $criteriaMatrix['blocks'] ?? [];
    $matrixZones = $criteriaMatrix['zones'] ?? [];
    $matrixCriteriaCount = collect($matrixBlocks)->sum(fn (array $block): int => count($block['criteria'] ?? []));
    $selectedMatrixZone = $selectedZoneId ?? null;
    $zoneColumnClasses = static function (int $zoneId) use ($selectedMatrixZone): string {
        if ($selectedMatrixZone === null) {
            return '';
        }

        return $selectedMatrixZone === $zoneId
            ? 'bg-brand-primary/5 border-l border-r border-brand-primary/20'
            : 'bg-slate-50/50';
    };
    $matrixSummary = static function (array $cell): string {
        $counts = $cell['counts'] ?? [];

        return sprintf(
            '%s · %d evaluables · Cumple: %d · Parcial: %d · No cumple: %d · No aplicable: %d · No evaluable: %d',
            $cell['percentage'] === null ? 'Sin datos' : number_format((float) $cell['percentage'], 1, ',', '.') . '%',
            $cell['evaluation_count'] ?? 0,
            $counts['cumple'] ?? 0,
            $counts['parcial'] ?? 0,
            $counts['no_cumple'] ?? 0,
            $counts['no_aplicable'] ?? 0,
            $counts['no_evaluable'] ?? 0,
        );
    };
@endphp

<section class="mt-8 border-t border-gray-100 pt-8" aria-labelledby="call-audits-matrix-title">
    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 id="call-audits-matrix-title" class="text-xl font-bold text-brand-secondary">Matriz de cumplimiento por zona</h2>
            <p class="mt-1 text-sm text-gray-500">Comparación de los criterios de la versión vigente en el periodo seleccionado.</p>
        </div>
        @if (($criteriaMatrix['version'] ?? null) !== null)
            <p class="text-left text-xs text-gray-500 sm:text-right">
                Versión: <span class="font-semibold text-brand-secondary">{{ $criteriaMatrix['version'] }}</span>
                @if (($criteriaMatrix['excluded_audit_count'] ?? 0) > 0)
                    <span class="mt-1 block">{{ $criteriaMatrix['excluded_audit_count'] }} {{ $criteriaMatrix['excluded_audit_count'] === 1 ? 'auditoría excluida' : 'auditorías excluidas' }} por versión anterior.</span>
                @endif
            </p>
        @endif
    </div>

    @if ($matrixBlocks === [])
        <p class="mt-4 rounded-xl border border-dashed border-gray-200 bg-slate-50 px-4 py-6 text-center text-sm text-gray-500">No hay datos territoriales de criterios para este ámbito.</p>
    @else
        <div class="mt-4 overflow-x-auto rounded-xl border border-gray-200">
            <table class="min-w-[48rem] w-full border-collapse text-left text-xs">
                <thead class="bg-slate-50 text-gray-500">
                    <tr>
                        <th scope="col" class="sticky left-0 z-20 min-w-[15rem] bg-slate-50 px-3 py-2.5 font-semibold sm:min-w-[19rem] sm:px-4">Criterio</th>
                        <th scope="col" class="border-l-2 border-gray-200 bg-slate-100 px-3 py-2.5 text-center font-semibold sm:px-4">{{ $criteriaMatrix['national_label'] ?? 'Nacional' }}</th>
                        @foreach ($matrixZones as $zone)
                            @php $isSelectedZone = $selectedMatrixZone !== null && (int) $selectedMatrixZone === (int) $zone['id']; @endphp
                            <th scope="col" class="min-w-[7rem] px-3 py-2.5 text-center font-semibold {{ $isSelectedZone ? 'bg-brand-primary/10 text-brand-primary border-l border-r border-brand-primary/20' : ($selectedMatrixZone !== null ? 'bg-slate-50/50' : '') }}">{{ $zone['name'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100" data-call-audits-matrix-body data-call-audits-matrix-row-count="{{ $matrixCriteriaCount }}">
                    @foreach ($matrixBlocks as $block)
                        @if (($block['name'] ?? '') !== '')
                            <tr class="bg-white">
                                <th scope="colgroup" class="sticky left-0 z-10 bg-white px-3 py-2.5 align-middle text-left text-[11px] font-semibold uppercase leading-4 tracking-[0.14em] text-gray-400 sm:px-4">{{ $block['name'] }}</th>
                                <td aria-hidden="true" class="border-l-2 border-gray-200 bg-slate-50/60 px-2 py-2.5"></td>
                                @foreach ($matrixZones as $zone)
                                    <td aria-hidden="true" class="px-2 py-2.5 {{ $zoneColumnClasses((int) $zone['id']) }}"></td>
                                @endforeach
                            </tr>
                        @endif
                        @foreach ($block['criteria'] as $criterion)
                            <tr>
                                <th scope="row" class="sticky left-0 z-10 bg-white px-3 py-2.5 align-middle font-medium leading-5 text-brand-secondary sm:px-4">{{ $criterion['id'] }} · {{ $criterion['name'] }}</th>
                                @php
                                    $nationalCell = $criterion['cells']['national'];
                                    $nationalLabel = $matrixSummary($nationalCell);
                                @endphp
                                <td class="border-l-2 border-gray-200 bg-slate-50 px-2 py-2 text-center align-middle">
                                    <span tabindex="0" title="{{ $nationalLabel }}" aria-label="{{ $criterion['id'] }} {{ $criterion['name'] }}, Nacional: {{ $nationalLabel }}" class="inline-flex min-w-[4.75rem] justify-center rounded-md px-2 py-1 font-semibold tabular-nums {{ \App\Support\CallAuditPresentation::complianceCellClass($nationalCell['percentage']) }}">{{ $nationalCell['percentage'] === null ? 'Sin datos' : number_format((float) $nationalCell['percentage'], 1, ',', '.') . '%' }}</span>
                                </td>
                                @foreach ($matrixZones as $zone)
                                    @php
                                        $zoneCell = $criterion['cells']['zones'][(string) $zone['id']] ?? ['percentage' => null, 'evaluation_count' => 0, 'counts' => []];
                                        $zoneLabel = $matrixSummary($zoneCell);
                                        $isSelectedZone = $selectedMatrixZone !== null && (int) $selectedMatrixZone === (int) $zone['id'];
                                    @endphp
                                    <td class="px-2 py-2 text-center align-middle {{ $zoneColumnClasses((int) $zone['id']) }}">
                                        <span tabindex="0" title="{{ $zoneLabel }}" aria-label="{{ $criterion['id'] }} {{ $criterion['name'] }}, {{ $zone['name'] }}: {{ $zoneLabel }}" class="inline-flex min-w-[4.75rem] justify-center rounded-md px-2 py-1 font-semibold tabular-nums {{ \App\Support\CallAuditPresentation::complianceCellClass($zoneCell['percentage']) }}">{{ $zoneCell['percentage'] === null ? 'Sin datos' : number_format((float) $zoneCell['percentage'], 1, ',', '.') . '%' }}</span>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-gray-500">
            <span><span class="mr-1 inline-block h-2.5 w-2.5 rounded-sm bg-emerald-500" aria-hidden="true"></span>Verde ≥85 %</span>
            <span><span class="mr-1 inline-block h-2.5 w-2.5 rounded-sm bg-amber-400" aria-hidden="true"></span>Ámbar 70–84,9 %</span>
            <span><span class="mr-1 inline-block h-2.5 w-2.5 rounded-sm bg-rose-500" aria-hidden="true"></span>Rojo &lt;70 %</span>
        </div>
    @endif
</section>
