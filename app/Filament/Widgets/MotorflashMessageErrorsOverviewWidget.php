<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\MotorflashMessageErrorsPage;
use App\Filament\Pages\EnreachErrorsPage;
use App\Filament\Pages\AppHrMotorErrorsPage;
use App\Models\EnreachErrorEvent;
use App\Models\MotorflashCommercialErrorGroup;
use App\Models\MotorflashLineIncident;
use App\Models\MotorflashLineReportReceipt;
use App\Services\AppHrMotorErrorService;
use Closure;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Illuminate\Support\Facades\Log;
use Throwable;

class MotorflashMessageErrorsOverviewWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = -1;

    protected ?string $heading = 'Errores IT';

    protected int | string | array $columnSpan = 'full';

    protected int | array | null $columns = [
        '@xl' => 4,
        '@lg' => 2,
        '@sm' => 1,
    ];

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return app_user_has_admin_permission(auth()->user(), 'motorflash-message-errors.view')
            || app_user_has_admin_permission(auth()->user(), 'enreach-errors.view')
            || app_user_has_admin_permission(auth()->user(), 'app-hr-motor-errors.view');
    }

    protected function getStats(): array
    {
        $stats = [];

        if (app_user_has_admin_permission(auth()->user(), 'motorflash-message-errors.view')) {
            $stats[] = $this->motorflashLineStat();
        }

        if (app_user_has_admin_permission(auth()->user(), 'enreach-errors.view')) {
            $stats[] = $this->integrationStat(
                configKey: 'services.enreach.integration_status',
                label: 'Enreach',
                color: '#8203F7',
                url: EnreachErrorsPage::getUrl(),
                metric: 'enreach_errors',
                query: fn (): int => EnreachErrorEvent::query()
                    ->whereNotNull('phone_normalized')
                    ->select('error_type', 'phone_normalized')
                    ->groupBy('error_type', 'phone_normalized')
                    ->get()
                    ->count(),
            );
        }

        if (app_user_has_admin_permission(auth()->user(), 'app-hr-motor-errors.view')) {
            $stats[] = $this->appHrMotorStat();
        }

        return $stats;
    }

    private function appHrMotorStat(): AdminOverviewStat
    {
        $service = app(AppHrMotorErrorService::class);
        $stat = AdminOverviewStat::make('APP HR Motor', '')
            ->icon('heroicon-o-exclamation-triangle')
            ->color('#E51A2E')
            ->url(AppHrMotorErrorsPage::getUrl());

        return $stat->value($this->safeCount(
            'app_hr_motor_errors',
            fn (): int => $service->unresolvedEmployeeCount() + $service->usersWithoutSalesforceIdCount(),
        ));
    }

    private function motorflashLineStat(): AdminOverviewStat
    {
        $stat = AdminOverviewStat::make('Motorflash Message', '')
            ->icon('heroicon-o-exclamation-triangle')
            ->color('#85C86D')
            ->url(MotorflashMessageErrorsPage::getUrl());

        try {
            $commercialGroups = MotorflashCommercialErrorGroup::query()
                ->whereIn('status', [
                    MotorflashCommercialErrorGroup::STATUS_OPEN,
                    MotorflashCommercialErrorGroup::STATUS_IN_PROCESS,
                ])
                ->count();

            $hasProcessedLineReport = MotorflashLineReportReceipt::query()->exists();

            if (! $hasProcessedLineReport && $commercialGroups === 0) {
                return $stat->description('Estado: Pendiente de integración');
            }

            $lineGroups = $hasProcessedLineReport
                ? MotorflashLineIncident::query()
                    ->where('status', '!=', MotorflashLineIncident::STATUS_CLOSED)
                    ->whereNotNull('phone_normalized')
                    ->count()
                : 0;

            return $stat->value($lineGroups + $commercialGroups);
        } catch (Throwable $exception) {
            report($exception);
            Log::error('No se pudo comprobar el estado de los informes de líneas de Motorflash.', [
                'metric' => 'motorflash_line_incidents',
                'exception' => $exception,
            ]);

            return $stat->value('N/D');
        }
    }

    private function integrationStat(string $configKey, string $label, string $color, string $url, string $metric, Closure $query): AdminOverviewStat
    {
        $stat = AdminOverviewStat::make($label, '')
            ->icon('heroicon-o-exclamation-triangle')
            ->color($color)
            ->url($url);

        if (config($configKey, 'pending') !== 'connected') {
            return $stat->description('Estado: Pendiente de integración');
        }

        return $stat->value($this->safeCount($metric, $query));
    }

    private function safeCount(string $metric, Closure $query): int | string
    {
        try {
            $value = $query();

            return is_int($value) && $value >= 0 ? $value : 'N/D';
        } catch (Throwable $exception) {
            report($exception);
            Log::error('No se pudo cargar la métrica de errores de integración del dashboard de Filament.', [
                'metric' => $metric,
                'exception' => $exception,
            ]);

            return 'N/D';
        }
    }
}
