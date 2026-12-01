@props([
    'score' => null,
    'decimals' => 2,
    'trimZeros' => true,
    'title' => 'Nota provisional',
])

@php
    $hasScore = $score !== null;
    $numericScore = $hasScore ? (float) $score : null;
    $scoreClass = ! $hasScore
        ? 'bg-gray-100 text-gray-700'
        : ($numericScore < 5
            ? 'bg-red-100 text-red-800'
            : ($numericScore <= 7.5 ? 'bg-yellow-100 text-yellow-800' : 'bg-blue-100 text-blue-800'));
    $formattedScore = $hasScore ? number_format($numericScore, (int) $decimals, ',', '.') : null;
    $scoreLabel = ! $hasScore
        ? 'Sin nota'
        : ($trimZeros ? rtrim(rtrim($formattedScore, '0'), ',') : $formattedScore) . '/10';
@endphp

<span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $scoreClass }}" title="{{ $title }}">{{ $scoreLabel }}</span>
