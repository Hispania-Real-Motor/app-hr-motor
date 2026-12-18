<?php

namespace App\Support;

use App\Models\User;
use App\Rules\UserEnreachExtensionRule;
use Illuminate\Validation\Rule;

final class UserCreationRules
{
    public static function for(?string $baseRole, ?string $extraRole, ?array $allowedBaseRoles = null, ?array $extraRoles = null): array
    {
        $roles = collect([$extraRole, ...($extraRoles ?? [])])
            ->filter(fn (mixed $role): bool => is_string($role) && filled($role))
            ->unique()
            ->values()
            ->all();
        $ranked = self::requiresSalesforceUserId($baseRole, $roles);
        $it = $extraRole === User::ROLE_INFORMATION_TECHNOLOGY;

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'company_entry_date' => ['required', 'date'],
            'job_position' => ['required', 'string', 'max:255'],
            'role' => ['required', 'string', Rule::in($allowedBaseRoles ?? array_keys(User::baseRoleLabels()))],
            'extra_role' => ['nullable', 'string', Rule::in(array_keys(User::extraRoleLabels()))],
            'extra_roles' => self::functionalRoleRules(),
            'phone' => ['nullable', 'string', 'max:32'],
            'enreach_extension' => ['nullable', 'string', 'max:20', new UserEnreachExtensionRule(action: 'crear')],
            'dealership_id' => ['nullable', 'integer', Rule::exists('dealerships', 'id')],
            'secondary_dealership_ids' => ['nullable', 'array'],
            'secondary_dealership_ids.*' => ['integer', 'distinct', Rule::exists('dealerships', 'id')],
            'salesforce_user_id' => [Rule::requiredIf($ranked), 'nullable', 'string', 'max:255', 'unique:users,salesforce_user_id'],
            ...self::scheduleRules($it),
        ];
    }

    public static function requiresSalesforceUserId(?string $baseRole, array|string|null $roles): bool
    {
        $roles = is_array($roles) ? $roles : [$roles];

        return $baseRole === User::ROLE_USER
            && array_intersect($roles, [
                User::ROLE_COMMERCIAL,
                User::ROLE_STORE_MANAGER,
                User::ROLE_AREA_MANAGER,
                User::ROLE_HR_NEWCARS,
                User::ROLE_CALL_CENTER,
            ]) !== [];
    }

    public static function functionalRoleRules(): array
    {
        return [
            'nullable',
            'array',
            'max:2',
        ];
    }

    public static function functionalRoleItemRules(): array
    {
        return [
            'string',
            Rule::in(array_keys(User::extraRoleLabels())),
        ];
    }

    public static function scheduleRules(bool $required): array
    {
        $rules = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday'] as $day) {
            foreach (['start', 'end'] as $part) {
                $rules["it_{$day}_{$part}"] = [$required ? 'required' : 'nullable', 'date_format:H:i'];
            }
        }
        return $rules;
    }
}
