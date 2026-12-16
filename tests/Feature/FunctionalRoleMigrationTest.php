<?php

namespace Tests\Feature;

use App\Models\AdminPermissionGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunctionalRoleMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_role_migration_preserves_permissions_and_effective_access(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
        ]);
        AdminPermissionGrant::query()->create([
            'permission_key' => 'users.manage',
            'user_id' => $user->id,
            'group_id' => null,
            'group_role' => null,
            'granted_by_user_id' => null,
        ]);
        AdminPermissionGrant::query()->create([
            'permission_key' => 'users.manage',
            'user_id' => null,
            'group_id' => null,
            'group_role' => User::ROLE_MARKETING,
            'is_revoked' => true,
            'granted_by_user_id' => null,
        ]);

        $beforePermissions = AdminPermissionGrant::query()
            ->where('user_id', $user->id)
            ->get(['permission_key', 'is_revoked'])
            ->map(fn (AdminPermissionGrant $grant): array => [$grant->permission_key, (bool) $grant->is_revoked])
            ->all();
        $beforeAccess = collect(app_admin_permission_keys())
            ->filter(fn (string $permission): bool => app_user_has_admin_permission($user, $permission))
            ->values()
            ->all();

        $migration = require database_path('migrations/2026_12_16_120000_create_user_functional_roles_table.php');
        $migration->down();
        $migration->up();

        $afterPermissions = AdminPermissionGrant::query()
            ->where('user_id', $user->id)
            ->get(['permission_key', 'is_revoked'])
            ->map(fn (AdminPermissionGrant $grant): array => [$grant->permission_key, (bool) $grant->is_revoked])
            ->all();
        $afterAccess = collect(app_admin_permission_keys())
            ->filter(fn (string $permission): bool => app_user_has_admin_permission($user->fresh(), $permission))
            ->values()
            ->all();

        $this->assertDatabaseHas('user_functional_roles', [
            'user_id' => $user->id,
            'role_key' => User::ROLE_MARKETING,
        ]);
        $this->assertSame($beforePermissions, $afterPermissions);
        $this->assertSame($beforeAccess, $afterAccess);
    }
}
