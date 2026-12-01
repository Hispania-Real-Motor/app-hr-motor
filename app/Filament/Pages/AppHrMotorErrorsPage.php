<?php

namespace App\Filament\Pages;

use App\Services\AppHrMotorErrorService;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;

class AppHrMotorErrorsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';
    protected static ?string $navigationLabel = 'Errores de APP HR Motor';
    protected static ?string $title = 'Errores de APP HR Motor';
    protected static ?string $slug = 'app-hr-motor-errors';
    protected static string|\UnitEnum|null $navigationGroup = 'Errores';
    protected static ?int $navigationSort = 12;
    protected static ?string $breadcrumb = 'APP HR Motor';
    protected string $view = 'filament.pages.app-hr-motor-errors';

    public static function canAccess(): bool
    {
        return app_user_has_admin_permission(auth()->user(), 'app-hr-motor-errors.view');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getBreadcrumbs(): array
    {
        return [
            Dashboard::getUrl() => 'Escritorio',
            self::getUrl() => 'APP HR Motor',
        ];
    }

    /** @return array<int, array{key: string, label: string, description: string, count: int|string, url: string, color: string}> */
    public function errorTypes(): array
    {
        return [[
            'key' => AppHrMotorErrorService::CATEGORY_UNRESOLVED_SALESFORCE_USER,
            'label' => 'Auditorías de llamadas sin usuario de Salesforce resuelto',
            'description' => 'IDs de Salesforce distintos sin correspondencia local',
            'count' => $this->unresolvedSalesforceUserCount(),
            'url' => AppHrMotorSalesforceUserErrorsPage::getUrl(),
            'color' => '#E51A2E',
        ], [
            'key' => 'users-without-salesforce-id',
            'label' => 'Usuarios sin ID de Salesforce',
            'description' => 'Comerciales, jefes de tienda y Call Center sin ID informado',
            'count' => $this->usersWithoutSalesforceIdCount(),
            'url' => AppHrMotorUsersWithoutSalesforceIdPage::getUrl(),
            'color' => '#E51A2E',
        ]];
    }

    private function unresolvedSalesforceUserCount(): int|string
    {
        try {
            return app(AppHrMotorErrorService::class)->unresolvedEmployeeCount();
        } catch (\Throwable $exception) {
            report($exception);

            return 'N/D';
        }
    }

    private function usersWithoutSalesforceIdCount(): int|string
    {
        try {
            return app(AppHrMotorErrorService::class)->usersWithoutSalesforceIdCount();
        } catch (\Throwable $exception) {
            report($exception);

            return 'N/D';
        }
    }
}
