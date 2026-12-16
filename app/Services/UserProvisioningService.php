<?php

namespace App\Services;

use App\Models\Dealership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserProvisioningService
{
    /** @throws QueryException */
    public function create(array $data, bool $preserveOptionalSalesforceUserId = false): User
    {
        $dealership = filled($data['dealership_id'] ?? null)
            ? Dealership::query()->find($data['dealership_id'])
            : null;
        $functionalRoles = collect($data['extra_roles'] ?? [$data['extra_role'] ?? null])
            ->filter(fn (mixed $role): bool => is_string($role) && filled($role))
            ->unique()
            ->take(2)
            ->values()
            ->all();
        $secondaryDealershipIds = collect($data['secondary_dealership_ids'] ?? [])
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $principalDealershipId = filled($data['dealership_id'] ?? null) ? (int) $data['dealership_id'] : null;
        if ($secondaryDealershipIds !== [] && Dealership::query()->whereIn('id', $secondaryDealershipIds)->count() !== count($secondaryDealershipIds)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'secondary_dealership_ids' => 'Hay una delegación secundaria que no existe.',
            ]);
        }
        if ($secondaryDealershipIds !== [] && $principalDealershipId === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'secondary_dealership_ids' => 'Selecciona una delegación principal antes de añadir secundarias.',
            ]);
        }
        if ($principalDealershipId !== null && in_array($principalDealershipId, $secondaryDealershipIds, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'secondary_dealership_ids' => 'La delegación principal no puede aparecer también como secundaria.',
            ]);
        }
        $extraRole = $functionalRoles[0] ?? null;
        $isIt = in_array(User::ROLE_INFORMATION_TECHNOLOGY, $functionalRoles, true);
        $isRanked = $data['role'] === User::ROLE_USER && array_intersect($functionalRoles, [
            User::ROLE_COMMERCIAL, User::ROLE_STORE_MANAGER, User::ROLE_AREA_MANAGER, User::ROLE_HR_NEWCARS,
        ]) !== [];
        $schedule = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday'] as $day) {
            foreach (['start', 'end'] as $part) {
                $key = "it_{$day}_{$part}";
                $schedule[$key] = $isIt ? ($data[$key] ?? null) : null;
            }
        }

        $user = User::query()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'company_entry_date' => $data['company_entry_date'],
            'job_position' => $data['job_position'],
            'role' => $data['role'],
            'extra_role' => $extraRole,
            'phone' => $data['phone'] ?? null,
            'enreach_extension' => $data['enreach_extension'] ?? null,
            'dealership' => $dealership?->name,
            'dealership_id' => $dealership?->id,
            'salesforce_user_id' => ($isRanked || $preserveOptionalSalesforceUserId)
                ? ($data['salesforce_user_id'] ?? null)
                : null,
            ...$schedule,
            'password' => Hash::make(Str::password(32)),
            'is_active' => false,
            'must_change_password' => true,
            'activated_at' => null,
            'invitation_sent_at' => null,
        ]);

        $user->functionalRoles()->createMany(array_map(
            static fn (string $role): array => ['role_key' => $role],
            $functionalRoles,
        ));
        $user->secondaryDealerships()->sync($secondaryDealershipIds);
        app(CompanyChatDefaultGroupSyncService::class)->syncUser($user->fresh(), true);

        return $user;
    }

    public function sendInvitation(User $user): string
    {
        return app(UserInvitationService::class)->resend($user);
    }
}
