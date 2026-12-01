<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\AppHrMotorErrorService;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AppHrMotorUsersWithoutSalesforceIdPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-minus';
    protected static ?string $navigationLabel = 'Usuarios sin ID de Salesforce';
    protected static ?string $title = 'Usuarios sin ID de Salesforce';
    protected static ?string $slug = 'app-hr-motor-errors/users-without-salesforce-id';
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $breadcrumb = 'Usuarios sin ID de Salesforce';
    protected string $view = 'filament.pages.app-hr-motor-users-without-salesforce-id';

    public bool $canEditUsers = false;

    public static function canAccess(): bool
    {
        return app_user_has_admin_permission(auth()->user(), 'app-hr-motor-errors.view');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->canEditUsers = UserResource::canViewAny();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->canEditUsers = UserResource::canViewAny();
    }

    public function getBreadcrumbs(): array
    {
        return [
            Dashboard::getUrl() => 'Escritorio',
            AppHrMotorErrorsPage::getUrl() => 'APP HR Motor',
            self::getUrl() => 'Usuarios sin ID de Salesforce',
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(AppHrMotorErrorService::class)->usersWithoutSalesforceIdQuery())
            ->defaultSort('name')
            ->recordUrl(function (User $record): ?string {
                if (! $this->canEditUsers || auth()->user()?->can('update', $record) !== true) {
                    return null;
                }

                return UserResource::getUrl('edit', ['record' => $record]);
            })
            ->columns([
                ImageColumn::make('avatar_url')
                    ->label('Foto')
                    ->circular()
                    ->grow(false)
                    ->imageSize(40)
                    ->width('3.5rem'),
                TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('affected_roles')
                    ->label('Roles correspondientes')
                    ->state(fn (User $record): string => implode(' · ', app(AppHrMotorErrorService::class)->affectedRoleLabels($record)))
                    ->wrap(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->state(function (User $record): string {
                        if ($record->isDisabled()) {
                            return 'Inactivo';
                        }

                        return $record->is_active ? 'Activo' : 'Inactivo';
                    })
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Activo' ? 'success' : 'gray'),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
