<?php

namespace App\Services;

use App\Models\EnreachCallAudit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AppHrMotorErrorService
{
    public const CATEGORY_UNRESOLVED_SALESFORCE_USER = 'unresolved-salesforce-users';

    private function employeeIdExpression(): string
    {
        return EnreachCallAudit::query()->getModel()->getConnection()->getDriverName() === 'pgsql'
            ? "enreach_call_audits.audit_result->'attribution'->>'employeeId'"
            : "json_extract(enreach_call_audits.audit_result, '$.attribution.employeeId')";
    }

    private function auditedWithEmployeeQuery(): Builder
    {
        $expression = $this->employeeIdExpression();

        $query = EnreachCallAudit::query()
            ->whereHas('transcription', fn (Builder $query): Builder => $query->where('audited_by_ai', true));

        if (EnreachCallAudit::query()->getModel()->getConnection()->getDriverName() === 'pgsql') {
            return $query
                ->whereRaw("jsonb_typeof(enreach_call_audits.audit_result->'attribution'->'employeeId') IN ('string', 'number')")
                ->whereRaw("NULLIF(BTRIM({$expression}), '') IS NOT NULL");
        }

        return $query->whereRaw("NULLIF(TRIM({$expression}), '') IS NOT NULL");
    }

    /** @return Collection<int, string> */
    public function distinctEmployeeIds(): Collection
    {
        $expression = $this->employeeIdExpression();

        return $this->auditedWithEmployeeQuery()
            ->selectRaw("{$expression} as employee_id")
            ->distinct()
            ->pluck('employee_id')
            ->map(fn (mixed $id): string => trim((string) $id))
            ->filter(fn (string $id): bool => $id !== '')
            ->values();
    }

    /** @return Collection<int, string> */
    public function unresolvedEmployeeIds(): Collection
    {
        $employeeIds = $this->distinctEmployeeIds();

        if ($employeeIds->isEmpty()) {
            return collect();
        }

        $resolvedIds = User::query()
            ->whereIn('salesforce_user_id', $employeeIds->all())
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->pluck('salesforce_user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        return $employeeIds
            ->diff($resolvedIds)
            ->values();
    }

    public function unresolvedEmployeeCount(): int
    {
        return $this->unresolvedEmployeeIds()->count();
    }

    /** @return array<int, string> */
    public function salesforceIdMissingRoleValues(): array
    {
        return [
            User::ROLE_COMMERCIAL,
            User::ROLE_STORE_MANAGER,
            User::ROLE_CALL_CENTER,
        ];
    }

    public function usersWithoutSalesforceIdQuery(): Builder
    {
        $roleValues = $this->salesforceIdMissingRoleValues();

        return User::query()
            ->where('is_active', true)
            ->whereNull('disabled_at')
            ->where(function (Builder $query) use ($roleValues): void {
                $query
                    ->whereIn('role', $roleValues)
                    ->orWhereIn('extra_role', $roleValues)
                    ->orWhereHas('functionalRoles', fn (Builder $roles): Builder => $roles->whereIn('role_key', $roleValues));
            })
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('salesforce_user_id')
                    ->orWhereRaw("TRIM(salesforce_user_id) = ''");
            });
    }

    public function usersWithoutSalesforceIdCount(): int
    {
        return (int) $this->usersWithoutSalesforceIdQuery()->count('users.id');
    }

    /** @return array<int, string> */
    public function affectedRoleLabels(User $user): array
    {
        $labels = User::roleLabels();

        return collect([$user->role, ...$user->functionalRoleKeys()])
            ->filter(fn (mixed $value): bool => is_string($value) && in_array($value, $this->salesforceIdMissingRoleValues(), true))
            ->map(fn (string $value): ?string => $labels[$value] ?? null)
            ->filter(fn (?string $label): bool => $label !== null)
            ->unique()
            ->values()
            ->all();
    }

    public function isUnresolved(string $employeeId): bool
    {
        return $employeeId !== '' && $this->unresolvedEmployeeIds()->contains($employeeId);
    }

    public function groupedUnresolvedQuery(): Builder
    {
        $expression = $this->employeeIdExpression();
        $unresolvedIds = $this->unresolvedEmployeeIds();

        $query = $this->auditedWithEmployeeQuery()
            ->selectRaw("{$expression} as employee_id")
            ->selectRaw('COUNT(DISTINCT enreach_call_audits.id) as audit_count')
            ->selectRaw('MAX(enreach_call_audits.created_at) as last_audit_at')
            ->groupByRaw($expression);

        if ($unresolvedIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(DB::raw($expression), $unresolvedIds->all());
    }

    public function auditsForEmployeeQuery(string $employeeId): Builder
    {
        $expression = $this->employeeIdExpression();

        return $this->auditedWithEmployeeQuery()
            ->whereRaw("{$expression} = ?", [$employeeId])
            ->with('transcription')
            ->orderByDesc('enreach_call_audits.created_at');
    }
}
