<?php

namespace App\Filament\Pages;

use App\Models\EnreachCallAudit;
use App\Services\AppHrMotorErrorService;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AppHrMotorSalesforceUserErrorDetailsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-minus';
    protected static ?string $navigationLabel = 'Incidencias del usuario Salesforce';
    protected static ?string $title = 'Incidencias del usuario Salesforce';
    protected static ?string $slug = 'app-hr-motor-errors/unresolved-salesforce-user';
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $breadcrumb = 'Incidencias del usuario Salesforce';
    protected string $view = 'filament.pages.app-hr-motor-salesforce-user-error-details';

    public string $employeeId = '';

    public static function canAccess(): bool
    {
        return app_user_has_admin_permission(auth()->user(), 'app-hr-motor-errors.view');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->employeeId = trim((string) request()->query('employee_id', ''));
        abort_unless(app(AppHrMotorErrorService::class)->isUnresolved($this->employeeId), 404);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(app(AppHrMotorErrorService::class)->isUnresolved($this->employeeId), 404);
    }

    public function getBreadcrumbs(): array
    {
        $breadcrumbs = [Dashboard::getUrl() => 'Escritorio'];

        $breadcrumbs[AppHrMotorErrorsPage::getUrl()] = 'APP HR Motor';

        return $breadcrumbs + [
            AppHrMotorSalesforceUserErrorsPage::getUrl() => 'Usuarios Salesforce sin resolver',
            self::getUrl(['employee_id' => $this->employeeId]) => 'Incidencias',
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(AppHrMotorErrorService::class)->auditsForEmployeeQuery($this->employeeId))
            ->recordUrl(function (EnreachCallAudit $record): ?string {
                if (! app_user_has_admin_permission(auth()->user(), 'call-audits.view')) {
                    return null;
                }

                return route('call-audits.show', $record);
            })
            ->columns([
                TextColumn::make('created_at')->label('Fecha y hora de la auditoría')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('transcription.call_puid')->label('PUID')->placeholder('Sin PUID'),
                TextColumn::make('transcription.salesforce_task_id')->label('Salesforce Task')->placeholder('Sin Task'),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
