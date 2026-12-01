<?php

namespace App\Filament\Pages;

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
use Illuminate\Database\Eloquent\Model;

class AppHrMotorSalesforceUserErrorsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-minus';
    protected static ?string $navigationLabel = 'Usuarios Salesforce sin resolver';
    protected static ?string $title = 'Usuarios Salesforce sin resolver';
    protected static ?string $slug = 'app-hr-motor-errors/unresolved-salesforce-users';
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $breadcrumb = 'Usuarios Salesforce sin resolver';
    protected string $view = 'filament.pages.app-hr-motor-salesforce-user-errors';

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
        $breadcrumbs = [Dashboard::getUrl() => 'Escritorio'];

        $breadcrumbs[AppHrMotorErrorsPage::getUrl()] = 'APP HR Motor';

        return $breadcrumbs + [self::getUrl() => 'Usuarios Salesforce sin resolver'];
    }

    public function getTableRecordKey(Model|array $record): string
    {
        return (string) (is_array($record) ? ($record['employee_id'] ?? '') : $record->employee_id);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(AppHrMotorErrorService::class)->groupedUnresolvedQuery())
            ->defaultSort(function (Builder $query, string $direction): Builder {
                if ($this->getTableSortColumn()) {
                    return $query;
                }

                return $query
                    ->orderBy('last_audit_at', $direction)
                    ->orderBy('employee_id');
            }, 'desc')
            ->defaultKeySort(false)
            ->recordUrl(fn (Model|array $record): string => AppHrMotorSalesforceUserErrorDetailsPage::getUrl([
                'employee_id' => $this->getTableRecordKey($record),
            ]))
            ->columns([
                TextColumn::make('employee_id')->label('ID de Salesforce'),
                TextColumn::make('audit_count')->label('Auditorías afectadas')->numeric()->sortable(),
                TextColumn::make('last_audit_at')->label('Última incidencia')->dateTime('d/m/Y H:i:s')->sortable(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
