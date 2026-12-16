<?php

namespace Tests\Feature;

use App\Filament\Resources\Dealerships\DealershipResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\AdminPermissionGrant;
use App\Models\Dealership;
use App\Models\User;
use App\Models\PurchaseLeaderboardEntry;
use App\Models\SalesLeaderboardEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DelegationAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_create_and_edit_persist_one_principal_and_multiple_secondaries(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $principal = Dealership::factory()->create(['name' => 'Principal']);
        $secondaryA = Dealership::factory()->create(['name' => 'Secundaria A']);
        $secondaryB = Dealership::factory()->create(['name' => 'Secundaria B']);

        Livewire::actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Usuario con delegaciones')
            ->set('data.email', 'delegaciones@example.com')
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Analista')
            ->set('data.role', User::ROLE_USER)
            ->set('data.extra_roles', [User::ROLE_MARKETING])
            ->set('data.dealership_id', $principal->id)
            ->set('data.secondary_dealership_ids', [$secondaryA->id, $secondaryB->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::query()->where('email', 'delegaciones@example.com')->firstOrFail();

        $this->assertSame($principal->id, $user->dealership_id);
        $this->assertSame([$secondaryA->id, $secondaryB->id], $user->secondaryDealerships()->pluck('dealerships.id')->all());

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->set('data.job_position', 'Analista senior')
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertSame([$secondaryA->id, $secondaryB->id], $user->fresh()->secondaryDealerships()->pluck('dealerships.id')->all());
    }

    public function test_secondary_delegation_cannot_be_principal_and_team_count_is_active_and_unique(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $principal = Dealership::factory()->create(['name' => 'Principal']);
        $secondary = Dealership::factory()->create(['name' => 'Secundaria']);
        $user = User::factory()->create([
            'dealership_id' => $principal->id,
            'is_active' => true,
            'disabled_at' => null,
        ]);
        $user->secondaryDealerships()->sync([$secondary->id]);

        $disabled = User::factory()->create(['dealership_id' => null, 'is_active' => false, 'disabled_at' => now()]);
        $disabled->secondaryDealerships()->sync([$secondary->id]);

        $listed = DealershipResource::getEloquentQuery()->whereKey($secondary->id)->firstOrFail();
        $this->assertSame(1, (int) $listed->users_count);
        $this->assertCount(1, $secondary->teamUsersQuery()->where('users.is_active', true)->whereNull('users.disabled_at')->get());

        Livewire::actingAs($admin);
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->set('data.dealership_id', $secondary->id)
            ->set('data.secondary_dealership_ids', [$secondary->id])
            ->call('save', false, false)
            ->assertHasFormErrors(['secondary_dealership_ids']);
    }

    public function test_multiple_roles_preserve_direct_permissions_and_add_the_other_role_grants(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
        ]);
        $user->functionalRoles()->create(['role_key' => User::ROLE_MARKETING]);
        AdminPermissionGrant::query()->create([
            'permission_key' => 'users.manage',
            'user_id' => $user->id,
            'group_id' => null,
            'group_role' => null,
            'granted_by_user_id' => null,
        ]);

        $before = collect(app_admin_permission_keys())
            ->filter(fn (string $permission): bool => app_user_has_admin_permission($user, $permission))
            ->values()
            ->all();

        AdminPermissionGrant::query()->create([
            'permission_key' => 'backoffice.tickets-it-recipients.manage',
            'user_id' => null,
            'group_id' => null,
            'group_role' => User::ROLE_INFORMATION_TECHNOLOGY,
            'granted_by_user_id' => null,
        ]);
        $user->functionalRoles()->create(['role_key' => User::ROLE_INFORMATION_TECHNOLOGY]);
        $user->refresh();

        $after = collect(app_admin_permission_keys())
            ->filter(fn (string $permission): bool => app_user_has_admin_permission($user, $permission))
            ->values()
            ->all();

        $this->assertSame($before, array_values(array_intersect($after, $before)));
        $this->assertTrue(app_user_has_admin_permission($user, 'backoffice.tickets-it-recipients.manage'));
        $this->assertTrue(app_user_has_admin_permission($user, 'users.manage'));
    }

    public function test_rankings_continue_to_use_only_the_principal_delegation(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $principal = Dealership::factory()->create(['name' => 'Delegación principal']);
        $secondaryA = Dealership::factory()->create(['name' => 'Delegación secundaria A']);
        $secondaryB = Dealership::factory()->create(['name' => 'Delegación secundaria B']);
        $commercial = User::factory()->create([
            'name' => 'Comercial principal',
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_COMMERCIAL,
            'dealership_id' => $principal->id,
            'dealership' => $principal->name,
            'salesforce_user_id' => 'SF-SECONDARY-001',
        ]);
        $commercial->functionalRoles()->createMany([
            ['role_key' => User::ROLE_COMMERCIAL],
            ['role_key' => User::ROLE_CALL_CENTER],
        ]);
        $commercial->secondaryDealerships()->sync([$secondaryA->id, $secondaryB->id]);

        SalesLeaderboardEntry::query()->create([
            'ranking_position' => 1,
            'user_id' => $commercial->id,
            'salesforce_user_id' => $commercial->salesforce_user_id,
            'seller_name' => $commercial->name,
            'total_sales' => 17,
            'synced_at' => now(),
        ]);
        PurchaseLeaderboardEntry::query()->create([
            'ranking_position' => 1,
            'user_id' => $commercial->id,
            'salesforce_user_id' => $commercial->salesforce_user_id,
            'seller_name' => $commercial->name,
            'total_purchases' => 9,
            'synced_at' => now(),
        ]);

        $commercial->refresh();

        $this->assertSame($principal->id, $commercial->assignedDealership?->id);
        $this->assertSame([$secondaryA->id, $secondaryB->id], $commercial->secondaryDealerships()->pluck('dealerships.id')->all());
        $this->assertSame($principal->id, SalesLeaderboardEntry::query()->firstOrFail()->user?->assignedDealership?->id);
        $this->assertSame($principal->id, PurchaseLeaderboardEntry::query()->firstOrFail()->user?->assignedDealership?->id);
        $this->assertSame(17.0, (float) SalesLeaderboardEntry::query()->firstOrFail()->total_sales);
        $this->assertSame(9.0, (float) PurchaseLeaderboardEntry::query()->firstOrFail()->total_purchases);
    }

    public function test_a_revocation_from_one_functional_role_wins_over_a_grant_from_the_other(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_USER]);
        $user->functionalRoles()->createMany([
            ['role_key' => User::ROLE_MARKETING],
            ['role_key' => User::ROLE_INFORMATION_TECHNOLOGY],
        ]);

        AdminPermissionGrant::query()->insert([
            [
                'permission_key' => 'users.manage',
                'group_role' => User::ROLE_MARKETING,
                'is_revoked' => true,
                'user_id' => null,
                'group_id' => null,
                'granted_by_user_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'permission_key' => 'users.manage',
                'group_role' => User::ROLE_INFORMATION_TECHNOLOGY,
                'is_revoked' => false,
                'user_id' => null,
                'group_id' => null,
                'granted_by_user_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->assertFalse(app_user_has_admin_permission($user->fresh(), 'users.manage'));

        AdminPermissionGrant::query()
            ->where('group_role', User::ROLE_MARKETING)
            ->where('permission_key', 'users.manage')
            ->delete();

        $this->assertTrue(app_user_has_admin_permission($user->fresh(), 'users.manage'));
    }
}
