@php
    $criteriaBlocks = $criteriaCompliance['blocks'] ?? [];
    $criteriaVersion = $criteriaCompliance['version'] ?? null;
    $excludedCriteriaAudits = (int) ($criteriaCompliance['excluded_audit_count'] ?? 0);
    $criteriaCount = collect($criteriaBlocks)->sum(fn (array $block): int => count($block['criteria'] ?? []));

    $criteriaSummary = static function (array $counts): string {
        return sprintf(
            'Evaluables: %d · Cumple: %d · Cumple parcialmente: %d · No cumple: %d · No aplicable: %d · No evaluable: %d',
            ($counts['cumple'] ?? 0) + ($counts['parcial'] ?? 0) + ($counts['no_cumple'] ?? 0),
            $counts['cumple'] ?? 0,
            $counts['parcial'] ?? 0,
            $counts['no_cumple'] ?? 0,
            $counts['no_aplicable'] ?? 0,
            $counts['no_evaluable'] ?? 0,
        );
    };
@endphp

<section class="mt-8 border-t border-gray-100 pt-8" aria-labelledby="call-audits-criteria-title">
    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 id="call-audits-criteria-title" class="text-xl font-bold text-brand-secondary">Cumplimiento por criterio</h2>
            <p class="mt-1 text-sm text-gray-500">Resultado de las evaluaciones válidas en el periodo y ámbito seleccionados.</p>
        </div>
        <div class="text-left text-xs text-gray-500 sm:text-right">
            @if ($criteriaVersion)
                <span>Versión de reglas: <span class="font-semibold text-brand-secondary">{{ $criteriaVersion }}</span></span>
            @else
                <span>Versión de reglas no identificada</span>
            @endif
            @if ($excludedCriteriaAudits > 0)
                <span class="mt-1 block">{{ $excludedCriteriaAudits }} {{ $excludedCriteriaAudits === 1 ? 'auditoría excluida' : 'auditorías excluidas' }} por versión anterior.</span>
            @endif
        </div>
    </div>

    <div class="mt-5" data-call-audits-criteria-body data-call-audits-criteria-row-count="{{ $criteriaCount }}">
        @if ($criteriaBlocks === [])
            <p class="rounded-xl border border-dashed border-gray-200 bg-slate-50 px-4 py-6 text-center text-sm text-gray-500">No hay evaluaciones de criterios disponibles para este ámbito.</p>
        @else
            <div class="grid gap-x-8 gap-y-5 lg:grid-cols-2">
                @foreach ($criteriaBlocks as $block)
                    <div class="min-w-0">
                        @if (($block['name'] ?? '') !== '')
                            <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-[0.14em] text-gray-500">{{ $block['name'] }}</h3>
                        @endif
                        <div class="divide-y divide-gray-100">
                            @foreach ($block['criteria'] as $criterion)
                                @php
                                    $percentage = $criterion['percentage'];
                                    $percentageLabel = $percentage === null ? 'Sin datos' : number_format($percentage, 1, ',', '.') . '%';
                                    $counts = $criterion['counts'] ?? [];
                                    $evaluationCount = (int) ($criterion['evaluation_count'] ?? 0);
                                    $accessibleSummary = $criteriaSummary($counts);
                                @endphp
                                <div class="py-2.5">
                                    <div class="flex items-start justify-between gap-3">
                                        <p class="min-w-0 break-words text-sm leading-5 font-semibold text-brand-secondary">{{ $criterion['id'] }} · {{ $criterion['name'] }}</p>
                                        <span class="w-16 shrink-0 text-right text-sm font-semibold tabular-nums text-brand-secondary">{{ $percentageLabel }}</span>
                                    </div>
                                    <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                                        @if ($percentage !== null)
                                            <span class="block h-full rounded-full {{ \App\Support\CallAuditPresentation::complianceBarClass($percentage) }}" style="width: {{ max(0, min(100, $percentage)) }}%"></span>
                                        @endif
                                    </div>
                                    <p class="mt-1.5 break-words text-xs leading-4 text-gray-500" title="{{ $accessibleSummary }}">
                                        <span class="sr-only">{{ $accessibleSummary }}</span>
                                        <span aria-hidden="true">Evaluables: {{ $evaluationCount }} · Cumple: {{ $counts['cumple'] ?? 0 }} · Parcial: {{ $counts['parcial'] ?? 0 }} · No cumple: {{ $counts['no_cumple'] ?? 0 }} · N/A: {{ $counts['no_aplicable'] ?? 0 }} · N/E: {{ $counts['no_evaluable'] ?? 0 }}</span>
                                    </p>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</section>
