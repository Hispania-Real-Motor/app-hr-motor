<?php

namespace App\Filament\Resources\Dealerships\Pages;

use App\Filament\Resources\Dealerships\DealershipResource;
use App\Models\Dealership;
use App\Models\DealershipActivityLog;
use App\Models\User;
use App\Services\DealershipActivityLogWriter;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDealership extends EditRecord
{
    protected static string $resource = DealershipResource::class;

    protected array $pendingActivityLogChanges = [];

    protected ?string $previousImagePath = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('deactivate')
                ->label('Desactivar delegación')
                ->icon('heroicon-o-pause-circle')
                ->color('warning')
                ->visible(fn (): bool => (bool) $this->getRecord()->is_active)
                ->requiresConfirmation()
                ->modalHeading('Desactivar delegación')
                ->modalDescription('La delegación seguirá disponible para consultar sus datos históricos y usuarios asignados, pero no podrá seleccionarse para nuevas asignaciones. ¿Quieres continuar?')
                ->action(fn (): bool => DealershipResource::changeActiveState($this->getRecord(), false)),
            Action::make('reactivate')
                ->label('Reactivar delegación')
                ->icon('heroicon-o-play-circle')
                ->color('success')
                ->visible(fn (): bool => ! (bool) $this->getRecord()->is_active)
                ->requiresConfirmation()
                ->modalHeading('Reactivar delegación')
                ->modalDescription('La delegación volverá a estar disponible para nuevas asignaciones. ¿Quieres continuar?')
                ->action(fn (): bool => DealershipResource::changeActiveState($this->getRecord(), true)),
            DeleteAction::make()
                ->label('Borrar')
                ->disabled(fn (): bool => $this->getRecord()->users()->exists() || $this->getRecord()->secondaryUsers()->exists())
                ->tooltip(fn (): ?string => $this->getRecord()->users()->exists() || $this->getRecord()->secondaryUsers()->exists()
                    ? 'No puedes eliminar una delegación con usuarios asignados.'
                    : 'Eliminar delegación')
                ->using(function (Dealership $record): bool {
                    if ($record->users()->exists() || $record->secondaryUsers()->exists()) {
                        return false;
                    }

                    $actor = auth()->user();

                    if (! $actor instanceof User) {
                        return false;
                    }

                    app(DealershipActivityLogWriter::class)->record(
                        actor: $actor,
                        dealership: $record,
                        action: DealershipActivityLog::ACTION_DELETED,
                    );

                    Dealership::deleteStoredImagePath($record->image_path);

                    return (bool) $record->delete();
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->previousImagePath = $this->getRecord()->image_path;
        $this->pendingActivityLogChanges = $this->buildChangeSet($this->getRecord(), $data);

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->previousImagePath !== null && $this->previousImagePath !== $this->getRecord()->image_path) {
            Dealership::deleteStoredImagePath($this->previousImagePath);
        }

        if ($this->pendingActivityLogChanges === []) {
            $this->previousImagePath = null;

            return;
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            $this->previousImagePath = null;

            return;
        }

        app(DealershipActivityLogWriter::class)->record(
            actor: $actor,
            dealership: $this->getRecord(),
            action: DealershipActivityLog::ACTION_UPDATED,
            changes: $this->pendingActivityLogChanges,
        );

        $this->pendingActivityLogChanges = [];
        $this->previousImagePath = null;
    }

    protected function buildChangeSet(Dealership $dealership, array $newValues): array
    {
        $labels = [
            'name' => 'Nombre',
            'image_path' => 'Foto',
            'salesforce_id' => 'ID Salesforce',
            'phone' => 'Teléfono',
            'google_maps_url' => 'URL Google Maps',
            'reviews_url' => 'URL Reseñas',
        ];

        return collect($newValues)
            ->filter(fn ($value, $field) => $dealership->{$field} !== $value)
            ->mapWithKeys(fn ($value, $field) => [
                $labels[$field] ?? $field => [
                    'from' => $field === 'image_path'
                        ? (filled($dealership->{$field}) ? 'Anterior' : null)
                        : $dealership->{$field},
                    'to' => $field === 'image_path'
                        ? (filled($value) ? 'Actualizada' : null)
                        : $value,
                ],
            ])
            ->all();
    }
}
