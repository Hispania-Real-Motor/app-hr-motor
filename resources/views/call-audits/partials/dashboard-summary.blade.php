<section data-call-audits-dashboard-summary aria-busy="false" aria-labelledby="call-audits-summary" class="rounded-3xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
    <h2 id="call-audits-summary" class="sr-only">Resumen de auditorías IA de llamadas</h2>
    <form method="GET" action="{{ route('call-audits.dashboard') }}" data-call-audits-dashboard-filter-form data-default-date-from="{{ $defaultDateFrom }}" data-default-date-to="{{ $defaultDateTo }}" class="mb-6 border-b border-gray-100 pb-6">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div>
                <label for="call-audits-zone" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-gray-500">Zona</label>
                <select
                    id="call-audits-zone"
                    name="zone_id"
                    data-call-audits-zone-filter
                    class="w-full rounded-xl border border-gray-300 bg-gray-50 px-3 py-2.5 pr-10 text-sm text-brand-secondary shadow-sm focus:border-brand-primary focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/30"
                >
                    <option value="">Todas las zonas</option>
                    @foreach ($zoneOptions as $zoneOptionId => $zoneOptionName)
                        <option value="{{ $zoneOptionId }}" @selected($selectedZoneId === $zoneOptionId)>{{ $zoneOptionName }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="call-audits-user-type" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-gray-500">Tipo de usuario</label>
                <select id="call-audits-user-type" name="user_type" data-call-audits-user-type-filter class="w-full rounded-xl border border-gray-300 bg-gray-50 px-3 py-2.5 pr-10 text-sm text-brand-secondary shadow-sm focus:border-brand-primary focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/30">
                    @foreach ($userTypeOptions as $userTypeOption => $userTypeLabel)
                        <option value="{{ $userTypeOption }}" @selected($userType === $userTypeOption)>{{ $userTypeLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="call-audits-date-from" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-gray-500">Desde</label>
                <input id="call-audits-date-from" name="date_from" type="date" value="{{ $dateFrom }}" max="{{ $dateMax }}" required data-call-audits-date-filter class="w-full rounded-xl border border-gray-300 bg-gray-50 px-3 py-2.5 text-sm text-brand-secondary shadow-sm focus:border-brand-primary focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/30">
            </div>
            <div>
                <label for="call-audits-date-to" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-gray-500">Hasta</label>
                <input id="call-audits-date-to" name="date_to" type="date" value="{{ $dateTo }}" min="{{ $dateFrom }}" max="{{ $dateMax }}" required data-call-audits-date-filter class="w-full rounded-xl border border-gray-300 bg-gray-50 px-3 py-2.5 text-sm text-brand-secondary shadow-sm focus:border-brand-primary focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/30">
            </div>
            <div class="flex items-end">
                <button type="button" data-call-audits-clear-filters class="h-[42px] w-full rounded-xl border border-gray-300 bg-white px-3 py-2.5 text-sm font-semibold text-brand-secondary transition hover:border-brand-primary/40 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/30">Limpiar filtros</button>
            </div>
        </div>
        <p data-call-audits-date-error class="mt-2 hidden text-sm font-medium text-red-700" role="alert"></p>
    </form>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <article class="rounded-2xl border border-gray-200 bg-slate-50 p-5">
            <p class="text-sm font-semibold text-gray-600">Nota media global</p>
        <p class="mt-3 text-3xl font-bold text-brand-secondary" data-call-audit-value data-call-audit-count-up data-call-audit-skeleton-width="64" data-count-up-number="{{ $averageScoreValue ?? '' }}" data-count-up-final="{{ $averageScore }}" data-count-up-decimals="1" x-data="callAuditCountUp()" x-init="init()">{{ $averageScore }}</p>
            <p class="mt-1 text-xs text-gray-500">Sobre 10 · notas emitidas</p>
        </article>
        <a href="{{ route('call-audits.index', array_merge($zoneQuery, ['score_filter' => 'with_score'])) }}" data-call-audit-metric-link aria-label="Ver auditorías computables, filtro Con nota" class="group rounded-2xl border border-gray-200 bg-slate-50 p-5 transition hover:border-brand-primary/40 hover:bg-brand-primary/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/40">
            <p class="text-sm font-semibold text-gray-600">Auditorías computables</p>
            <p class="mt-3 text-3xl font-bold text-brand-secondary" data-call-audit-value data-call-audit-count-up data-call-audit-skeleton-width="80" data-count-up-number="{{ $computableCount }}" data-count-up-final="{{ $computableCount }}" data-count-up-decimals="0" x-data="callAuditCountUp()" x-init="init()">{{ $computableCount }}</p>
            <p class="mt-1 text-xs text-gray-500">Con nota del evaluador</p>
        </a>
        <article class="rounded-2xl border border-gray-200 bg-slate-50 p-5">
            <p class="text-sm font-semibold text-gray-600">Cobertura media</p>
            <p class="mt-3 text-3xl font-bold text-brand-secondary" data-call-audit-value data-call-audit-count-up data-call-audit-skeleton-width="110" data-count-up-number="{{ $averageCoverageValue ?? '' }}" data-count-up-final="{{ $averageCoverage }}" data-count-up-decimals="1" data-count-up-suffix="%" x-data="callAuditCountUp()" x-init="init()">{{ $averageCoverage }}</p>
            <p class="mt-1 text-xs text-gray-500">Auditorías con cobertura registrada</p>
        </article>
        <a href="{{ route('call-audits.index', array_merge($zoneQuery, ['requires_listening' => '1'])) }}" data-call-audit-metric-link aria-label="Ver críticos de auditoría, filtro Llamadas a revisar" class="group rounded-2xl border border-gray-200 bg-slate-50 p-5 transition hover:border-brand-primary/40 hover:bg-brand-primary/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/40">
            <p class="text-sm font-semibold text-gray-600">Críticos de auditoría</p>
            <p class="mt-3 text-3xl font-bold text-brand-secondary" data-call-audit-value data-call-audit-count-up data-call-audit-skeleton-width="48" data-count-up-number="{{ $criticalCount }}" data-count-up-final="{{ $criticalCount }}" data-count-up-decimals="0" x-data="callAuditCountUp()" x-init="init()">{{ $criticalCount }}</p>
            <p class="mt-1 text-xs text-gray-500">Requieren escucha del responsable</p>
        </a>
    </div>
    @if ($showTerritorialComparisons)
        @include('call-audits.partials.territorial-comparison')
        @include('call-audits.partials.delegation-ranking')
    @endif
    @include('call-audits.partials.score-evolution')
    @include('call-audits.partials.call-type-distribution')
    @include('call-audits.partials.criteria-compliance')
    @if ($showTerritorialComparisons)
        @include('call-audits.partials.criteria-matrix')
    @endif
</section>
