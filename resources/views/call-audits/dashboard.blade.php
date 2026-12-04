@extends('layouts.app')

@section('title', 'Panel de auditorías IA de llamadas')

@section('content')
    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        <div class="mb-8 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <p class="text-sm font-semibold uppercase tracking-[0.18em] text-brand-primary">Empresa</p>
                <h1 class="mt-2 text-3xl font-bold text-brand-secondary">Panel de auditorías IA de llamadas</h1>
                <p class="mt-2 max-w-3xl text-sm leading-6 text-gray-600">
                    Resumen de las llamadas auditadas visibles para ti. Las valoraciones son provisionales y pueden requerir contraste con el audio.
                </p>
            </div>
            <a href="{{ route('call-audits.index', $zoneQuery) }}" class="inline-flex shrink-0 items-center justify-center rounded-xl bg-brand-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:brightness-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/40">
                Ver todas las llamadas
            </a>
        </div>

        <p data-call-audits-dashboard-loading class="sr-only" role="status" aria-live="polite"></p>
        <p data-call-audits-dashboard-error role="alert" class="mb-4 hidden rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-800">
            No se ha podido actualizar la zona. Se mantienen los últimos datos cargados.
            <button type="button" data-call-audits-dashboard-retry class="ml-2 font-semibold underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-red-700/40">
                Reintentar
            </button>
        </p>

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
                    <p
                        class="mt-3 text-3xl font-bold text-brand-secondary"
                        data-call-audit-count-up data-call-audit-skeleton-width="64"
                        data-count-up-number="{{ $averageScoreValue ?? '' }}"
                        data-count-up-final="{{ $averageScore }}"
                        data-count-up-decimals="1"
                        x-data="callAuditCountUp()"
                        x-init="init()"
                    >{{ $averageScore }}</p>
                    <p class="mt-1 text-xs text-gray-500">Sobre 10 · notas emitidas</p>
                </article>
                <a
                    href="{{ route('call-audits.index', array_merge($zoneQuery, ['score_filter' => 'with_score'])) }}"
                    data-call-audit-metric-link
                    aria-label="Ver auditorías computables, filtro Con nota"
                    class="group rounded-2xl border border-gray-200 bg-slate-50 p-5 transition hover:border-brand-primary/40 hover:bg-brand-primary/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/40"
                >
                    <p class="text-sm font-semibold text-gray-600">Auditorías computables</p>
                    <p
                        class="mt-3 text-3xl font-bold text-brand-secondary"
                        data-call-audit-count-up data-call-audit-skeleton-width="80"
                        data-count-up-number="{{ $computableCount }}"
                        data-count-up-final="{{ $computableCount }}"
                        data-count-up-decimals="0"
                        x-data="callAuditCountUp()"
                        x-init="init()"
                    >{{ $computableCount }}</p>
                    <p class="mt-1 text-xs text-gray-500">Con nota del evaluador</p>
                </a>
                <article class="rounded-2xl border border-gray-200 bg-slate-50 p-5">
                    <p class="text-sm font-semibold text-gray-600">Cobertura media</p>
                    <p
                        class="mt-3 text-3xl font-bold text-brand-secondary"
                        data-call-audit-count-up data-call-audit-skeleton-width="110"
                        data-count-up-number="{{ $averageCoverageValue ?? '' }}"
                        data-count-up-final="{{ $averageCoverage }}"
                        data-count-up-decimals="1"
                        data-count-up-suffix="%"
                        x-data="callAuditCountUp()"
                        x-init="init()"
                    >{{ $averageCoverage }}</p>
                    <p class="mt-1 text-xs text-gray-500">Auditorías con cobertura registrada</p>
                </article>
                <a
                    href="{{ route('call-audits.index', array_merge($zoneQuery, ['requires_listening' => '1'])) }}"
                    data-call-audit-metric-link
                    aria-label="Ver críticos de auditoría, filtro Llamadas a revisar"
                    class="group rounded-2xl border border-gray-200 bg-slate-50 p-5 transition hover:border-brand-primary/40 hover:bg-brand-primary/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/40"
                >
                    <p class="text-sm font-semibold text-gray-600">Críticos de auditoría</p>
                    <p
                        class="mt-3 text-3xl font-bold text-brand-secondary"
                        data-call-audit-count-up data-call-audit-skeleton-width="48"
                        data-count-up-number="{{ $criticalCount }}"
                        data-count-up-final="{{ $criticalCount }}"
                        data-count-up-decimals="0"
                        x-data="callAuditCountUp()"
                        x-init="init()"
                    >{{ $criticalCount }}</p>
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
    </div>

    <style>
        .call-audit-skeleton {
            display: inline-block;
            flex: 0 0 auto;
            width: 64px !important;
            height: 15px !important;
            max-width: none;
            border-radius: 5px !important;
            background: linear-gradient(90deg, rgb(203 213 225 / 0.72) 0%, rgb(226 232 240 / 0.9) 42%, rgb(203 213 225 / 0.72) 84%);
            background-size: 220% 100%;
            animation: call-audit-skeleton-shimmer 1.35s linear infinite;
        }

        .call-audit-skeleton-slot {
            display: flex;
            width: 100%;
            height: 36px;
            align-items: center;
        }

        .call-audit-chart-skeleton {
            display: block;
            height: 12px;
            border-radius: 5px;
            background: linear-gradient(90deg, rgb(203 213 225 / 0.72) 0%, rgb(226 232 240 / 0.9) 42%, rgb(203 213 225 / 0.72) 84%);
            background-size: 220% 100%;
            animation: call-audit-skeleton-shimmer 1.35s linear infinite;
        }

        .call-audit-chart-skeleton-row {
            display: grid;
            min-height: 52px;
            grid-template-columns: minmax(6.75rem, 10.5rem) minmax(0, 1fr) 5.5rem;
            align-items: center;
            gap: 0.75rem;
            padding: 0.25rem 0;
        }

        .call-audit-criteria-skeleton-row {
            display: grid;
            grid-template-areas: "name percentage" "bar bar" "breakdown breakdown";
            grid-template-columns: minmax(0, 1fr) 4rem;
            gap: 0.75rem;
            padding: 0.625rem 0;
        }

        .call-audit-criteria-skeleton-row span:nth-child(1) { grid-area: name; }
        .call-audit-criteria-skeleton-row span:nth-child(2) { grid-area: bar; }
        .call-audit-criteria-skeleton-row span:nth-child(3) { grid-area: percentage; justify-self: end; }
        .call-audit-criteria-skeleton-row span:nth-child(4) { grid-area: breakdown; }

        .call-audit-criteria-skeleton-row .call-audit-chart-skeleton {
            height: 8px;
        }

        .call-audit-pie-skeleton {
            width: min(100%, 250px);
            aspect-ratio: 1;
            margin-inline: auto;
            border-radius: 9999px;
            background: linear-gradient(90deg, rgb(203 213 225 / 0.72) 0%, rgb(226 232 240 / 0.9) 42%, rgb(203 213 225 / 0.72) 84%);
            background-size: 220% 100%;
            animation: call-audit-skeleton-shimmer 1.35s linear infinite;
        }

        .call-audit-type-slice {
            cursor: pointer;
            transform-box: view-box;
            transform-origin: 50% 50%;
            transition: transform 180ms ease;
        }

        .call-audit-type-pie-surface,
        .call-audit-type-pie-svg {
            position: absolute;
            inset: 12px;
            width: calc(100% - 24px);
            height: calc(100% - 24px);
        }

        .call-audit-type-pie-surface {
            border-radius: 9999px;
        }

        .call-audit-type-pie-svg {
            overflow: visible;
        }

        .call-audit-type-slice-link:focus {
            outline: none;
        }

        .call-audit-type-slice-link:focus-visible {
            outline: 3px solid rgb(15 118 110 / 0.85);
            outline-offset: 3px;
        }

        .call-audit-type-slice:hover,
        a:focus-visible > .call-audit-type-slice {
            transform: scale(1.035);
        }

        @media (min-width: 640px) {
            .call-audit-chart-skeleton-row {
                grid-template-columns: 11rem minmax(0, 1fr) 7rem;
            }
        }

        @keyframes call-audit-skeleton-shimmer {
            from { background-position: 100% 0; }
            to { background-position: -120% 0; }
        }

        @media (prefers-reduced-motion: reduce) {
            .call-audit-skeleton {
                animation: none;
            }

            .call-audit-chart-skeleton {
                animation: none;
            }

            .call-audit-pie-skeleton {
                animation: none;
            }

            .call-audit-type-slice {
                transition: none;
            }

            .call-audit-criteria-skeleton-row .call-audit-chart-skeleton {
                animation: none;
            }
        }
    </style>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('callAuditTypePie', () => ({
                tooltip: {
                    visible: false,
                    label: '',
                    count: '',
                    percentage: '',
                },
                showTooltip(dataset) {
                    this.tooltip = {
                        visible: true,
                        label: dataset.tooltipLabel ?? '',
                        count: dataset.tooltipCount ?? '',
                        percentage: dataset.tooltipPercentage ?? '',
                    };
                },
                hideTooltip() {
                    this.tooltip.visible = false;
                },
            }));

            Alpine.data('callAuditCountUp', () => ({
                init() {
                    const element = this.$el;
                    const finalText = element.dataset.countUpFinal ?? element.textContent.trim();
                    const rawNumber = element.dataset.countUpNumber ?? '';
                    const finalValue = Number(rawNumber);
                    const decimals = Number(element.dataset.countUpDecimals ?? 0);
                    const suffix = element.dataset.countUpSuffix ?? '';

                    const showFinalValue = () => {
                        element.textContent = finalText;
                    };

                    if (
                        rawNumber === ''
                        || !Number.isFinite(finalValue)
                        || window.matchMedia('(prefers-reduced-motion: reduce)').matches
                        || typeof window.requestAnimationFrame !== 'function'
                        || typeof window.performance?.now !== 'function'
                    ) {
                        showFinalValue();
                        return;
                    }

                    const formatValue = (value) => {
                        const fixed = decimals > 0 ? value.toFixed(decimals) : String(Math.round(value));
                        return fixed.replace('.', ',') + suffix;
                    };

                    try {
                        const visualValue = document.createElement('span');
                        const accessibleValue = document.createElement('span');
                        visualValue.setAttribute('aria-hidden', 'true');
                        accessibleValue.className = 'sr-only';
                        accessibleValue.textContent = finalText;
                        visualValue.textContent = formatValue(0);
                        element.textContent = '';
                        element.append(visualValue, accessibleValue);

                        let completed = false;
                        let fallbackTimer;
                        const finish = () => {
                            if (completed) {
                                return;
                            }

                            completed = true;
                            window.clearTimeout(fallbackTimer);
                            showFinalValue();
                        };

                        fallbackTimer = window.setTimeout(finish, 950);
                        const startedAt = window.performance.now();
                        const animate = (timestamp) => {
                            const progress = Math.min((timestamp - startedAt) / 700, 1);
                            const easedProgress = 1 - ((1 - progress) ** 3);
                            visualValue.textContent = formatValue(finalValue * easedProgress);

                            if (progress < 1) {
                                window.requestAnimationFrame(animate);
                                return;
                            }

                            finish();
                        };

                        window.requestAnimationFrame(animate);
                    } catch (error) {
                        showFinalValue();
                    }
                },
            }));
        });

        document.addEventListener('DOMContentLoaded', () => {
            let summary = document.querySelector('[data-call-audits-dashboard-summary]');
            const errorMessage = document.querySelector('[data-call-audits-dashboard-error]');
            let activeRequest;
            let requestSequence = 0;
            let lastSuccessfulHtml = summary?.outerHTML ?? '';
            let lastSuccessfulUrl = window.location.href;
            let lastFailedUrl = null;
            let skeletonTimer;

            if (!summary) {
                return;
            }

            const setMetricLinksDisabled = (disabled) => {
                summary.querySelectorAll('[data-call-audit-metric-link]').forEach((link) => {
                    link.classList.toggle('pointer-events-none', disabled);
                    link.classList.toggle('opacity-60', disabled);

                    if (disabled) {
                        link.setAttribute('aria-disabled', 'true');
                        link.setAttribute('tabindex', '-1');
                    } else {
                        link.removeAttribute('aria-disabled');
                        link.removeAttribute('tabindex');
                    }
                });
            };

            const setRankingControlsDisabled = (disabled) => {
                summary.querySelectorAll('[data-call-audits-ranking-sort-link], [data-call-audits-ranking-toggle]').forEach((control) => {
                    control.classList.toggle('pointer-events-none', disabled);
                    control.classList.toggle('opacity-60', disabled);
                    control.setAttribute('aria-disabled', disabled ? 'true' : 'false');

                    if (disabled) {
                        control.setAttribute('tabindex', '-1');
                    } else {
                        control.removeAttribute('tabindex');
                    }
                });
            };

            const setLoading = (isLoading, requestId = null, showEvolutionLoading = false) => {
                window.clearTimeout(skeletonTimer);
                summary.setAttribute('aria-busy', isLoading ? 'true' : 'false');
                setMetricLinksDisabled(isLoading);
                setRankingControlsDisabled(isLoading);

                const evolutionLoading = summary.querySelector('[data-call-audits-evolution-loading]');
                if (evolutionLoading) {
                    evolutionLoading.classList.toggle('hidden', !(isLoading && showEvolutionLoading));
                    evolutionLoading.classList.toggle('flex', isLoading && showEvolutionLoading);
                }

                if (loadingMessage) {
                    loadingMessage.textContent = isLoading ? 'Actualizando resumen' : '';
                }

                if (!isLoading) {
                    return;
                }

                skeletonTimer = window.setTimeout(() => {
                    if (requestId !== requestSequence) {
                        return;
                    }

                    summary.querySelectorAll('[data-call-audit-count-up]').forEach((value) => {
                        const width = value.dataset.callAuditSkeletonWidth ?? '64';
                        value.innerHTML = `<span class="call-audit-skeleton-slot"><span class="call-audit-skeleton" style="width: ${width}px !important" aria-hidden="true"></span></span>`;
                    });

                    const territorialBody = summary.querySelector('[data-call-audits-territorial-body]');
                    const territorialRowCount = Number(territorialBody?.dataset.callAuditsTerritorialRowCount ?? 0);

                    if (territorialBody && territorialRowCount > 0) {
                        territorialBody.innerHTML = `<div class="mb-1 grid grid-cols-[minmax(6.75rem,10.5rem)_minmax(0,1fr)_5.5rem] items-end gap-3 text-[11px] font-semibold text-gray-300 sm:grid-cols-[11rem_minmax(0,1fr)_7rem]" aria-hidden="true"><span></span><div class="flex w-full justify-between"><span>0</span><span>5</span><span>10</span></div><span class="text-right">Media</span></div><div aria-hidden="true">${Array.from({ length: territorialRowCount }, () => '<div class="call-audit-chart-skeleton-row"><span class="call-audit-chart-skeleton" style="width: 78%"></span><span class="call-audit-chart-skeleton" style="width: 100%"></span><span class="call-audit-chart-skeleton" style="width: 90%"></span></div>').join('')}</div>`;
                    }

                    const callTypeBody = summary.querySelector('[data-call-audits-call-type-body]');
                    const callTypeCount = Number(callTypeBody?.dataset.callAuditsCallTypeCount ?? 0);

                    if (callTypeBody && callTypeCount > 0) {
                        callTypeBody.innerHTML = '<div class="grid items-center gap-6 md:grid-cols-[minmax(13rem,18rem)_minmax(0,1fr)]" aria-hidden="true"><span class="call-audit-pie-skeleton"></span><div class="grid gap-3 sm:grid-cols-2">' + Array.from({ length: callTypeCount }, () => '<span class="call-audit-chart-skeleton" style="width: 82%"></span>').join('') + '</div></div>';
                    }

                    const rankingBody = summary.querySelector('[data-call-audits-ranking-body]');
                    const rankingRowCount = Number(rankingBody?.dataset.callAuditsRankingRowCount ?? 0);

                    if (rankingBody && rankingRowCount > 0) {
                        rankingBody.innerHTML = Array.from({ length: rankingRowCount }, () => '<tr aria-hidden="true"><td class="px-4 py-4"><span class="call-audit-chart-skeleton" style="width: 78%"></span></td><td class="px-4 py-4"><span class="call-audit-chart-skeleton" style="width: 70%"></span></td><td class="px-4 py-4"><span class="call-audit-chart-skeleton" style="width: 58%"></span></td><td class="px-4 py-4"><span class="call-audit-chart-skeleton" style="width: 40%"></span></td><td class="px-4 py-4"><span class="call-audit-chart-skeleton" style="width: 62%"></span></td><td class="px-4 py-4"><span class="call-audit-chart-skeleton" style="width: 35%"></span></td></tr>').join('');
                    }

                    const criteriaBody = summary.querySelector('[data-call-audits-criteria-body]');
                    const criteriaRowCount = Number(criteriaBody?.dataset.callAuditsCriteriaRowCount ?? 0);

                    if (criteriaBody) {
                        const skeletonCount = criteriaRowCount > 0 ? criteriaRowCount : 6;
                        criteriaBody.innerHTML = `<div class="divide-y divide-gray-100" aria-hidden="true">${Array.from({ length: skeletonCount }, () => '<div class="call-audit-criteria-skeleton-row"><span class="call-audit-chart-skeleton" style="width: 78%"></span><span class="call-audit-chart-skeleton" style="width: 100%"></span><span class="call-audit-chart-skeleton" style="width: 70%"></span><span class="call-audit-chart-skeleton" style="width: 92%"></span></div>').join('')}</div>`;
                    }

                    const matrixBody = summary.querySelector('[data-call-audits-matrix-body]');
                    const matrixRowCount = Number(matrixBody?.dataset.callAuditsMatrixRowCount ?? 0);

                    if (matrixBody) {
                        const matrixSkeletonCount = matrixRowCount > 0 ? matrixRowCount : 6;
                        const matrixTable = matrixBody.closest('table');
                        const matrixColumns = Math.max(0, (matrixTable?.querySelectorAll('thead th').length ?? 2) - 2);
                        matrixBody.innerHTML = Array.from({ length: matrixSkeletonCount }, () => `<tr aria-hidden="true"><th scope="row" class="sticky left-0 z-10 bg-white px-3 py-2.5"><span class="call-audit-chart-skeleton" style="width: 80%"></span></th><td class="border-l-2 border-gray-200 bg-slate-50 px-2 py-2"><span class="call-audit-chart-skeleton mx-auto" style="width: 4.75rem"></span></td>${Array.from({ length: Math.max(0, matrixColumns) }, () => '<td class="px-2 py-2"><span class="call-audit-chart-skeleton mx-auto" style="width: 4.75rem"></span></td>').join('')}</tr>`).join('');
                    }
                }, 150);
            };

            const restoreLastSuccessfulState = () => {
                summary.outerHTML = lastSuccessfulHtml;
                summary = document.querySelector('[data-call-audits-dashboard-summary]');
                window.Alpine?.initTree(summary);
                window.history.replaceState({}, '', lastSuccessfulUrl);
            };

            const setDateError = (message) => {
                const dateError = summary.querySelector('[data-call-audits-date-error]');

                if (!dateError) {
                    return;
                }

                dateError.textContent = message ?? '';
                dateError.classList.toggle('hidden', !message);
            };

            const validateDateRange = () => {
                const dateFrom = summary.querySelector('[name="date_from"]');
                const dateTo = summary.querySelector('[name="date_to"]');

                if (!dateFrom || !dateTo) {
                    return false;
                }

                dateTo.min = dateFrom.value || '';

                if (!dateFrom.value || !dateTo.value) {
                    setDateError('Indica las fechas Desde y Hasta.');
                    return false;
                }

                if (dateTo.value < dateFrom.value) {
                    setDateError('La fecha Hasta no puede ser anterior a Desde.');
                    return false;
                }

                if (dateFrom.value > dateTo.value) {
                    setDateError('El rango de fechas no es válido.');
                    return false;
                }

                setDateError(null);
                return true;
            };

            const buildFilterUrl = () => {
                const form = summary.querySelector('[data-call-audits-dashboard-filter-form]');
                const url = new URL(window.location.href);
                const zone = form?.querySelector('[name="zone_id"]')?.value ?? '';
                const dateFrom = form?.querySelector('[name="date_from"]')?.value ?? '';
                const dateTo = form?.querySelector('[name="date_to"]')?.value ?? '';

                ['zone_id', 'date_from', 'date_to', 'user_type', 'ranking_expanded', 'ajax'].forEach((key) => url.searchParams.delete(key));
                if (zone !== '') url.searchParams.set('zone_id', zone);
                url.searchParams.set('date_from', dateFrom);
                url.searchParams.set('date_to', dateTo);
                const userType = form?.querySelector('[name="user_type"]')?.value ?? 'commercials';
                if (userType !== 'commercials') url.searchParams.set('user_type', userType);

                return url;
            };

            const clearDashboardFilters = () => {
                const form = summary.querySelector('[data-call-audits-dashboard-filter-form]');
                const zone = form?.querySelector('[name="zone_id"]');
                const dateFrom = form?.querySelector('[name="date_from"]');
                const dateTo = form?.querySelector('[name="date_to"]');
                const userType = form?.querySelector('[name="user_type"]');

                if (!form || !dateFrom || !dateTo) {
                    return;
                }

                zone.value = '';
                userType.value = 'commercials';
                dateFrom.value = form.dataset.defaultDateFrom ?? dateFrom.value;
                dateTo.value = form.dataset.defaultDateTo ?? dateTo.value;
                dateTo.min = dateFrom.value;
                setDateError(null);

                const url = new URL(window.location.href);
                ['zone_id', 'date_from', 'date_to', 'user_type', 'ranking_sort', 'ranking_direction', 'ranking_expanded', 'ajax'].forEach((key) => url.searchParams.delete(key));
                loadZone(url, { showEvolutionLoading: false });
            };

            const loadZone = async (url, options = {}) => {
                const requestUrl = new URL(url, window.location.origin);
                const requestId = ++requestSequence;
                requestUrl.searchParams.set('ajax', '1');
                activeRequest?.abort();
                activeRequest = new AbortController();
                errorMessage?.classList.add('hidden');
                setLoading(true, requestId, options.showEvolutionLoading === true);

                try {
                    const response = await fetch(requestUrl, {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        signal: activeRequest.signal,
                    });

                    if (requestId !== requestSequence) {
                        return;
                    }

                    if (!response.ok) {
                        if (response.status === 422) {
                            const validationPayload = await response.json().catch(() => ({}));
                            const validationMessage = Object.values(validationPayload.errors ?? {}).flat()[0] ?? validationPayload.message;
                            throw Object.assign(new Error('El rango de fechas no es válido.'), { validationMessage });
                        }

                        throw new Error('No se ha podido actualizar el resumen.');
                    }

                    const payload = await response.json();
                    const fragment = new DOMParser().parseFromString(payload.html, 'text/html');
                    const nextSummary = fragment.querySelector('[data-call-audits-dashboard-summary]');

                    if (!nextSummary) {
                        throw new Error('Respuesta del panel no válida.');
                    }

                    summary.outerHTML = nextSummary.outerHTML;
                    summary = document.querySelector('[data-call-audits-dashboard-summary]');
                    lastSuccessfulHtml = summary.outerHTML;
                    requestUrl.searchParams.delete('ajax');
                    lastSuccessfulUrl = requestUrl.toString();
                    lastFailedUrl = null;
                    window.history.pushState({}, '', lastSuccessfulUrl);
                    window.Alpine?.initTree(summary);
                    setLoading(false);
                } catch (error) {
                    if (error.name === 'AbortError' || requestId !== requestSequence) {
                        return;
                    }

                    requestUrl.searchParams.delete('ajax');
                    lastFailedUrl = requestUrl.toString();
                    restoreLastSuccessfulState();
                    setLoading(false);
                    if (error.validationMessage) {
                        setDateError(error.validationMessage);
                    } else {
                        errorMessage?.classList.remove('hidden');
                    }
                }
            };

            const loadingMessage = document.querySelector('[data-call-audits-dashboard-loading]');
            const retryButton = document.querySelector('[data-call-audits-dashboard-retry]');

            retryButton?.addEventListener('click', () => {
                if (lastFailedUrl) {
                    loadZone(lastFailedUrl);
                }
            });

            document.addEventListener('click', (event) => {
                const clearFilters = event.target.closest('[data-call-audits-clear-filters]');

                if (clearFilters) {
                    event.preventDefault();
                    clearDashboardFilters();
                    return;
                }

                const sortLink = event.target.closest('[data-call-audits-ranking-sort-link]');

                if (sortLink) {
                    event.preventDefault();
                    loadZone(sortLink.href);
                    return;
                }

                const toggle = event.target.closest('[data-call-audits-ranking-toggle]');

                if (!toggle) {
                    return;
                }

                const rankingBody = summary.querySelector('[data-call-audits-ranking-body]');
                const extraRows = rankingBody?.querySelectorAll('[data-ranking-extra-row]') ?? [];
                const expanded = toggle.getAttribute('aria-expanded') === 'true';
                const nextExpanded = !expanded;

                extraRows.forEach((row) => {
                    row.hidden = !nextExpanded;
                });
                toggle.setAttribute('aria-expanded', nextExpanded ? 'true' : 'false');
                toggle.textContent = nextExpanded ? 'Mostrar menos' : 'Mostrar más';

                const visibleCount = nextExpanded ? rankingBody?.querySelectorAll('tr').length ?? 0 : (rankingBody?.querySelectorAll('tr:not([hidden])').length ?? 0);
                const totalCount = rankingBody?.querySelectorAll('tr').length ?? 0;
                summary.querySelector('[data-call-audits-ranking-count]')?.replaceChildren(document.createTextNode(`Mostrando ${visibleCount} de ${totalCount} delegaciones`));

                const url = new URL(window.location.href);
                if (nextExpanded) {
                    url.searchParams.set('ranking_expanded', '1');
                } else {
                    url.searchParams.delete('ranking_expanded');
                }
                window.history.replaceState({}, '', url);
            });

            document.addEventListener('change', (event) => {
                const zoneFilter = event.target.closest('[data-call-audits-zone-filter]');
                const userTypeFilter = event.target.closest('[data-call-audits-user-type-filter]');
                const dateFilter = event.target.closest('[data-call-audits-date-filter]');

                if (!zoneFilter && !userTypeFilter && !dateFilter) {
                    return;
                }

                if (!validateDateRange()) {
                    return;
                }

                loadZone(buildFilterUrl(), { showEvolutionLoading: Boolean(zoneFilter || userTypeFilter) });
            });

            window.addEventListener('popstate', () => {
                loadZone(window.location.href);
            });
        });
    </script>
@endsection
