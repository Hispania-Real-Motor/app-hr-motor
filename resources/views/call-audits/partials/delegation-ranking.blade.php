@php
    $rankingTotal = count($delegationRankingRows);
    $rankingVisible = $delegationRankingExpanded ? $rankingTotal : min(10, $rankingTotal);
    $rankingQuery = $zoneQuery;
@endphp

<section data-call-audits-delegation-ranking aria-labelledby="call-audits-delegation-ranking-title" class="mt-6 rounded-3xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h2 id="call-audits-delegation-ranking-title" class="text-xl font-bold text-brand-secondary">Ranking de delegaciones</h2>
            <p class="mt-1 text-sm text-gray-500">Comparativa de calidad y volumen de auditorías por delegación.</p>
        </div>
        <p data-call-audits-ranking-count class="text-xs text-gray-500">Mostrando {{ $rankingVisible }} de {{ $rankingTotal }} delegaciones</p>
    </div>

    @if ($rankingTotal === 0)
        <p class="mt-5 rounded-xl bg-slate-50 px-4 py-6 text-center text-sm text-gray-500">No hay delegaciones disponibles.</p>
    @else
        <div class="mt-4 overflow-x-auto rounded-2xl border border-gray-100">
            <table class="min-w-[760px] w-full divide-y divide-gray-100 text-left text-sm">
                <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        @foreach (['delegation' => 'Delegación', 'zone' => 'Zona', 'score' => 'Nota media', 'audits' => 'Auditorías totales', 'coverage' => 'Cobertura media', 'critical' => 'Críticos'] as $column => $label)
                            @php
                                $isActive = $delegationRankingSort === $column;
                                $nextDirection = $isActive && $delegationRankingDirection === 'asc' ? 'desc' : 'asc';
                                $sortParams = array_merge($rankingQuery, [
                                    'ranking_sort' => $column,
                                    'ranking_direction' => $nextDirection,
                                    'ranking_expanded' => $delegationRankingExpanded ? '1' : null,
                                ]);
                                $sortParams = array_filter($sortParams, fn (mixed $value): bool => $value !== null && $value !== '');
                                $sortUrl = route('call-audits.dashboard', $sortParams);
                                $ariaSort = $isActive ? ($delegationRankingDirection === 'asc' ? 'ascending' : 'descending') : 'none';
                            @endphp
                            <th scope="col" aria-sort="{{ $ariaSort }}" class="px-4 py-3 {{ $column === 'score' || $column === 'audits' || $column === 'coverage' || $column === 'critical' ? 'text-right' : '' }}">
                                <a href="{{ $sortUrl }}" data-call-audits-ranking-sort-link class="inline-flex items-center gap-1.5 rounded-md py-1 text-left hover:text-brand-secondary focus:outline-none focus:ring-2 focus:ring-brand-primary/40 {{ $column === 'score' || $column === 'audits' || $column === 'coverage' || $column === 'critical' ? 'float-right' : '' }}" aria-label="Ordenar por {{ $label }} ({{ $nextDirection === 'asc' ? 'ascendente' : 'descendente' }})">
                                    <span>{{ $label }}</span>
                                    <span aria-hidden="true" class="text-sm {{ $isActive ? 'text-brand-primary' : 'text-gray-400' }}">{{ $isActive ? ($delegationRankingDirection === 'asc' ? '↑' : '↓') : '↕' }}</span>
                                </a>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody data-call-audits-ranking-body data-call-audits-ranking-row-count="{{ $rankingTotal }}" class="divide-y divide-gray-100">
                    @foreach ($delegationRankingRows as $index => $row)
                        @php
                            $scoreLabel = $row['score'] === null ? 'Sin nota' : number_format((float) $row['score'], 1, ',', '.') . '/10';
                            $coverageLabel = $row['coverage'] === null ? 'Sin datos' : number_format((float) $row['coverage'], 1, ',', '.') . '%';
                            $isExtra = ! $delegationRankingExpanded && $index >= 10;
                            $tooltip = $row['delegation'] . ' · ' . $row['zone'] . ' · Nota: ' . $scoreLabel . ' · Auditorías totales: ' . $row['audit_count'] . ' · Cobertura: ' . $coverageLabel . ' · Críticos: ' . $row['critical_count'];
                        @endphp
                        <tr data-ranking-extra-row @if ($isExtra) hidden @endif class="hover:bg-gray-50" title="{{ $tooltip }}">
                            <td class="px-4 py-3 font-medium text-brand-secondary">{{ $row['delegation'] }}</td>
                            <td class="px-4 py-3 text-gray-600">{{ $row['zone'] }}</td>
                            <td class="px-4 py-3 text-right">
                                <x-call-audits.score-pill :score="$row['score']" :decimals="1" :trim-zeros="false" title="Nota media" />
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-gray-700">{{ $row['audit_count'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-gray-600">{{ $coverageLabel }}</td>
                            <td class="px-4 py-3 text-right">
                                @if ($row['critical_count'] > 0)
                                    <span class="inline-flex rounded-full bg-red-100 px-2.5 py-1 text-xs font-semibold text-red-800">{{ $row['critical_count'] }}</span>
                                @else
                                    <span class="text-gray-500">0</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($rankingTotal > 10)
            <button type="button" data-call-audits-ranking-toggle class="mt-4 inline-flex items-center rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-brand-secondary shadow-sm transition hover:border-brand-primary hover:text-brand-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-primary/40" aria-expanded="{{ $delegationRankingExpanded ? 'true' : 'false' }}">
                {{ $delegationRankingExpanded ? 'Mostrar menos' : 'Mostrar más' }}
            </button>
        @endif
    @endif
</section>
