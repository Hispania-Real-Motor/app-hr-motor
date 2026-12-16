<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunctionalRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_have_two_functional_roles_without_changing_the_base_role(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_USER]);

        $user->functionalRoles()->createMany([
            ['role_key' => User::ROLE_STORE_MANAGER],
            ['role_key' => User::ROLE_AREA_MANAGER],
        ]);

        $user->refresh();

        $this->assertSame(User::ROLE_USER, $user->role);
        $this->assertSame([
            User::ROLE_AREA_MANAGER,
            User::ROLE_STORE_MANAGER,
        ], $user->functionalRoleKeys());
        $this->assertTrue($user->isStoreManager());
        $this->assertTrue($user->isRankedCommercial());
        $this->assertStringContainsString('Jefe de tienda', $user->role_label);
        $this->assertStringContainsString('Área Manager', $user->role_label);
    }

    public function test_removing_the_last_functional_assignment_does_not_restore_it_from_compatibility_column(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_CALL_CENTER,
        ]);

        $user->functionalRoles()->create(['role_key' => User::ROLE_CALL_CENTER]);
        $user->functionalRoles()->delete();
        $user->forceFill(['extra_role' => null])->saveQuietly();
        $user->refresh();

        $this->assertSame([], $user->functionalRoleKeys());
        $this->assertFalse($user->hasFunctionalRole(User::ROLE_CALL_CENTER));
    }

    public function test_role_viewer_exposes_one_deduplicated_option_for_a_real_combination(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $first = User::factory()->create(['role' => User::ROLE_USER]);
        $first->functionalRoles()->createMany([
            ['role_key' => User::ROLE_STORE_MANAGER],
            ['role_key' => User::ROLE_AREA_MANAGER],
        ]);
        $second = User::factory()->create(['role' => User::ROLE_USER]);
        $second->functionalRoles()->createMany([
            ['role_key' => User::ROLE_AREA_MANAGER],
            ['role_key' => User::ROLE_STORE_MANAGER],
        ]);

        $options = app_role_viewer_options($admin);
        $combinationKeys = array_keys(array_filter($options, fn (string $key): bool => str_starts_with($key, 'combo:'), ARRAY_FILTER_USE_KEY));

        $this->assertCount(1, $combinationKeys);
        $this->assertSame('combo:usuario|area_manager|jefe_tienda', $combinationKeys[0]);
    }
}
