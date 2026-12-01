<?php

namespace App\Console\Commands;

use App\Models\EnreachCallAudit;
use App\Models\User;
use App\Models\Zone;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseCallAuditTerritorialCounts extends Command
{
    protected $signature = 'call-audits:diagnose-territorial-counts
        {--user-id= : Usuario que debe tener call-audits.view}
        {--from= : Fecha inicial YYYY-MM-DD en la zona horaria de la aplicación}
        {--to= : Fecha final YYYY-MM-DD en la zona horaria de la aplicación}';

    protected $description = 'Diagnostica en solo lectura la conciliación nacional/territorial de auditorías IA.';

    public function handle(): int
    {
        $user = User::query()->find((int) $this->option('user-id'));

        if ($user === null || ! app_user_has_admin_permission($user, 'call-audits.view')) {
            $this->error('El usuario indicado no existe o no tiene call-audits.view.');

            return self::FAILURE;
        }

        $timezone = config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $fromDate = (string) ($this->option('from') ?: $today->subDays(29)->toDateString());
        $toDate = (string) ($this->option('to') ?: $today->toDateString());

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate) || $toDate < $fromDate) {
            $this->error('El rango debe usar fechas YYYY-MM-DD y Hasta no puede ser anterior a Desde.');

            return self::FAILURE;
        }

        $storageTimezone = config('database.connections.enreach_ai.timezone', 'UTC');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $fromDate, $timezone)->startOfDay()->setTimezone($storageTimezone);
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $toDate, $timezone)->addDay()->startOfDay()->setTimezone($storageTimezone);
        $query = EnreachCallAudit::query()
            ->join('enreach_call_transcriptions', 'enreach_call_transcriptions.id', '=', 'enreach_call_audits.transcription_id')
            ->where('enreach_call_transcriptions.audited_by_ai', true)
            ->where('enreach_call_audits.created_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('enreach_call_audits.created_at', '<', $until->format('Y-m-d H:i:s'))
            ->whereNotNull('enreach_call_audits.score');
        $driver = $query->getConnection()->getDriverName();
        $employeeExpression = $driver === 'pgsql'
            ? "enreach_call_audits.audit_result->'attribution'->>'employeeId'"
            : "json_extract(enreach_call_audits.audit_result, '$.attribution.employeeId')";

        $stats = $query
            ->selectRaw($employeeExpression . ' as employee_id')
            ->selectRaw('SUM(enreach_call_audits.score) as score_sum')
            ->selectRaw('COUNT(enreach_call_audits.score) as audit_count')
            ->groupBy(DB::raw($employeeExpression))
            ->get();

        $zoneOptions = Zone::query()->orderBy('name')->pluck('name', 'id')->all();
        $employeeZones = [];
        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereNotNull('dealership_id')
            ->whereHas('assignedDealership')
            ->with('assignedDealership:id,zone_id')
            ->get(['id', 'salesforce_user_id', 'dealership_id']);

        foreach ($users as $localUser) {
            $employeeId = trim((string) $localUser->salesforce_user_id);
            $zoneId = $localUser->assignedDealership?->zone_id;

            if ($employeeId !== '' && $zoneId !== null && array_key_exists((int) $zoneId, $zoneOptions)) {
                $employeeZones[$employeeId][(int) $zoneId] = true;
            }
        }

        $employeeToZone = collect($employeeZones)
            ->filter(fn (array $zones): bool => count($zones) === 1)
            ->map(fn (array $zones): int => (int) array_key_first($zones));
        $nationalCount = 0;
        $nationalSum = 0.0;
        $zoneCounts = array_fill_keys(array_map('intval', array_keys($zoneOptions)), 0);

        foreach ($stats as $stat) {
            $count = (int) $stat->audit_count;
            $nationalCount += $count;
            $nationalSum += (float) ($stat->score_sum ?? 0);
            $zoneId = $employeeToZone->get(trim((string) ($stat->employee_id ?? '')));

            if ($zoneId !== null) {
                $zoneCounts[$zoneId] = ($zoneCounts[$zoneId] ?? 0) + $count;
            }
        }

        $resolvedCount = array_sum($zoneCounts);
        $this->table(['Ámbito', 'Auditorías con nota', 'Suma de notas', 'Media'], [
            ['Nacional', $nationalCount, number_format($nationalSum, 2, ',', '.'), $nationalCount > 0 ? number_format($nationalSum / $nationalCount, 2, ',', '.') : 'Sin datos'],
            ['Sin zona resuelta', $nationalCount - $resolvedCount, '-', '-'],
        ]);
        $this->table(
            ['Zona', 'Auditorías con nota'],
            collect($zoneCounts)->map(fn (int $count, int $zoneId): array => [$zoneOptions[$zoneId] ?? (string) $zoneId, $count])->values()->all(),
        );

        return self::SUCCESS;
    }
}
