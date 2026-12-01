<x-filament-panels::page>
    <div class="mb-6 rounded-xl border border-primary-200 bg-primary-50 px-4 py-3 dark:border-primary-800 dark:bg-primary-950/30">
        <p class="text-sm font-semibold text-primary-800 dark:text-primary-200">ID de Salesforce: {{ $employeeId }}</p>
        <p class="mt-1 text-sm text-primary-700 dark:text-primary-300">
            Estas auditorías no tienen correspondencia con un usuario local de la aplicación.
            @if (app_user_has_admin_permission(auth()->user(), 'call-audits.view'))
                Puedes abrir el detalle de cada auditoría para revisar la llamada.
            @else
                No tienes permiso para abrir el detalle de las auditorías.
            @endif
        </p>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
