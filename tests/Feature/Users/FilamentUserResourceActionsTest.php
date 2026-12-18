<?php

namespace Tests\Feature\Users;

use App\Models\User;
use App\Models\Dealership;
use App\Models\AdminPermissionGrant;
use App\Services\UserDeactivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\UserResource;
use Tests\TestCase;

class FilamentUserResourceActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_create_and_edit_forms_only_render_base_and_functional_role_controls(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'extra_role' => null,
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(UserResource::getUrl('create'))
            ->assertOk()
            ->assertSee('Rol base')
            ->assertSee('Roles funcionales')
            ->assertDontSee('Extra role')
            ->assertDontSee('Rol adicional');

        $this->actingAs($admin)
            ->get(UserResource::getUrl('edit', ['record' => $user]))
            ->assertOk()
            ->assertSee('Rol base')
            ->assertSee('Roles funcionales')
            ->assertDontSee('Extra role')
            ->assertDontSee('Rol adicional');
    }

    public function test_admin_sees_delete_and_deactivate_actions_in_filament_users_table(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Usuario base',
            'role' => User::ROLE_USER,
            'extra_role' => null,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get('/backoffice/usuarios');

        $response
            ->assertOk()
            ->assertSee('Borrar', false)
            ->assertSee('Desactivar', false);
    }

    public function test_admin_sees_activate_action_for_deactivated_users(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Usuario desactivado',
            'role' => User::ROLE_USER,
            'is_active' => false,
            'disabled_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get('/backoffice/usuarios');

        $response
            ->assertOk()
            ->assertSee('Activar', false);
    }

    public function test_admin_can_reactivate_a_deactivated_user_from_filament(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'is_active' => false,
            'disabled_at' => now(),
            'disabled_by' => $admin->id,
            'disabled_reason' => 'Baja de empleado',
        ]);

        Livewire::actingAs($admin);

        Livewire::test(\App\Filament\Resources\Users\Pages\ListUsers::class)
            ->callTableAction('reactivate', $user);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'is_active' => true,
            'disabled_at' => null,
            'disabled_by' => null,
            'disabled_reason' => null,
        ]);

        $this->assertDatabaseHas('user_activity_logs', [
            'action' => \App\Models\UserActivityLog::ACTION_REACTIVATED,
            'actor_user_id' => $admin->id,
            'target_user_id' => $user->id,
        ]);
    }

    public function test_filament_can_send_a_password_reset_email_to_an_active_user(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'email' => 'activo@example.com',
            'is_active' => true,
        ]);

        Password::shouldReceive('broker->sendResetLink')
            ->once()
            ->with(['email' => $user->email])
            ->andReturn(Password::RESET_LINK_SENT);

        Livewire::actingAs($admin);

        Livewire::test(\App\Filament\Resources\Users\Pages\ListUsers::class)
            ->callTableAction('resetPassword', $user);

        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_manager_does_not_see_delete_action_and_can_only_deactivate_plain_users(): void
    {
        $manager = User::factory()->create([
            'role' => User::ROLE_MANAGER,
            'is_active' => true,
        ]);

        AdminPermissionGrant::query()->create([
            'permission_key' => 'users.manage',
            'user_id' => $manager->id,
            'group_id' => null,
            'group_role' => null,
            'granted_by_user_id' => null,
        ]);

        User::factory()->create([
            'name' => 'Usuario base',
            'role' => User::ROLE_USER,
            'extra_role' => null,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Admin de prueba',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $response = $this->actingAs($manager)->get('/backoffice/usuarios');

        $response
            ->assertOk()
            ->assertDontSee('Borrar', false)
            ->assertSee('Desactivar', false);

        $service = app(UserDeactivationService::class);

        $plainUser = User::query()->where('role', User::ROLE_USER)->firstOrFail();
        $adminUser = User::query()->where('role', User::ROLE_ADMIN)->whereKeyNot($manager->id)->firstOrFail();

        $this->assertTrue($service->canDeactivate($manager, $plainUser));
        $this->assertFalse($service->canDeactivate($manager, $adminUser));
    }

    public function test_admin_can_download_users_csv_from_filament(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Usuario CSV',
            'email' => 'csv@example.com',
            'role' => User::ROLE_USER,
            'extra_role' => null,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get('/usuarios/exportar-csv');

        $response
            ->assertOk()
            ->assertDownload()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_create_user_shows_specific_error_when_enreach_extension_is_already_assigned(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Usuario existente',
            'email' => 'existente@example.com',
            'enreach_extension' => '1234',
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Nuevo usuario')
            ->set('data.email', 'nuevo@example.com')
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Comercial')
            ->set('data.role', User::ROLE_USER)
            ->set('data.enreach_extension', '1234')
            ->call('create')
            ->assertHasFormErrors(['enreach_extension'])
            ->assertSee('Usuario existente')
            ->assertSee('Activo');
    }

    public function test_create_user_allows_zero_functional_roles(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Nuevo usuario')
            ->set('data.email', 'nuevo@example.com')
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Comercial')
            ->set('data.role', User::ROLE_USER)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'nuevo@example.com',
            'extra_role' => null,
        ]);
    }

    public function test_filament_create_requires_salesforce_id_for_ranked_extra_roles(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Comercial sin Salesforce')
            ->set('data.email', 'filament-comercial-sin-sf@example.com')
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Comercial')
            ->set('data.role', User::ROLE_USER)
            ->set('data.extra_roles', [User::ROLE_COMMERCIAL])
            ->call('create')
            ->assertHasFormErrors(['salesforce_user_id']);
    }

    public function test_filament_create_requires_salesforce_id_for_call_center_alone_or_second_role(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'extra_role' => null,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        foreach ([
            ['email' => 'call-center-alone@example.com', 'roles' => [User::ROLE_CALL_CENTER]],
            ['email' => 'call-center-second@example.com', 'roles' => [User::ROLE_MARKETING, User::ROLE_CALL_CENTER]],
        ] as $case) {
            Livewire::test(CreateUser::class)
                ->set('data.name', 'Call Center')
                ->set('data.email', $case['email'])
                ->set('data.company_entry_date', '2024-01-02')
                ->set('data.job_position', 'Call Center')
                ->set('data.role', User::ROLE_USER)
                ->set('data.extra_roles', $case['roles'])
                ->call('create')
                ->assertHasFormErrors(['salesforce_user_id']);
        }

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Call Center con ID')
            ->set('data.email', 'call-center-with-id@example.com')
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Call Center')
            ->set('data.role', User::ROLE_USER)
            ->set('data.extra_roles', [User::ROLE_MARKETING, User::ROLE_CALL_CENTER])
            ->set('data.salesforce_user_id', 'SF-CALL-CENTER-001')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'call-center-with-id@example.com',
            'salesforce_user_id' => 'SF-CALL-CENTER-001',
        ]);
    }

    public function test_filament_edit_blocks_call_center_without_id_and_preserves_id_when_roles_change(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'extra_role' => null,
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
            'salesforce_user_id' => 'SF-CALL-CENTER-EDIT-001',
            'is_active' => true,
        ]);
        $user->functionalRoles()->create(['role_key' => User::ROLE_MARKETING]);

        Livewire::actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->set('data.extra_roles', [User::ROLE_CALL_CENTER])
            ->set('data.salesforce_user_id', null)
            ->call('save', false, false)
            ->assertHasFormErrors(['salesforce_user_id']);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->set('data.extra_roles', [User::ROLE_MARKETING, User::ROLE_CALL_CENTER])
            ->set('data.salesforce_user_id', 'SF-CALL-CENTER-EDIT-001')
            ->set('data.job_position', 'Call Center senior')
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'salesforce_user_id' => 'SF-CALL-CENTER-EDIT-001',
            'job_position' => 'Call Center senior',
        ]);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->set('data.extra_roles', [User::ROLE_MARKETING])
            ->set('data.job_position', 'Marketing senior')
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'salesforce_user_id' => 'SF-CALL-CENTER-EDIT-001',
            'job_position' => 'Marketing senior',
        ]);
    }

    public function test_filament_create_saves_an_optional_salesforce_id_for_other_extra_roles(): void
    {
        Notification::fake();
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Marketing con Salesforce')
            ->set('data.email', 'filament-marketing-con-sf@example.com')
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Marketing')
            ->set('data.role', User::ROLE_USER)
            ->set('data.extra_roles', [User::ROLE_MARKETING])
            ->set('data.salesforce_user_id', 'SF-FILAMENT-MARKETING-001')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'filament-marketing-con-sf@example.com',
            'salesforce_user_id' => 'SF-FILAMENT-MARKETING-001',
        ]);
    }

    public function test_filament_edit_keeps_salesforce_id_when_extra_role_changes(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
            'salesforce_user_id' => 'SF-FILAMENT-KEEP-001',
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->set('data.extra_roles', [User::ROLE_ADMINISTRATION])
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'extra_role' => User::ROLE_ADMINISTRATION,
            'salesforce_user_id' => 'SF-FILAMENT-KEEP-001',
        ]);
    }

    public function test_edit_user_shows_specific_error_when_enreach_extension_is_already_assigned(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        User::factory()->create([
            'name' => 'Usuario conflictivo',
            'email' => 'conflictivo@example.com',
            'enreach_extension' => '4321',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'name' => 'Usuario a editar',
            'email' => 'editar@example.com',
            'enreach_extension' => '2001',
            'role' => User::ROLE_USER,
            'extra_role' => null,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->set('data.enreach_extension', '4321')
            ->call('save', false, false)
            ->assertHasFormErrors(['enreach_extension'])
            ->assertSee('Usuario conflictivo')
            ->assertSee('Activo');
    }

    public function test_editing_only_delegation_keeps_record_email_and_initializes_form_with_record_email(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $oldDealership = Dealership::factory()->create();
        $newDealership = Dealership::factory()->create();
        $user = User::factory()->create([
            'email' => 'usuario-7@example.com',
            'role' => User::ROLE_USER,
            'extra_role' => null,
            'dealership_id' => $oldDealership->id,
            'dealership' => $oldDealership->name,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->assertSet('data.email', 'usuario-7@example.com')
            ->set('data.dealership_id', $newDealership->id)
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'usuario-7@example.com',
            'dealership_id' => $newDealership->id,
            'dealership' => $newDealership->name,
        ]);
    }

    public function test_filament_email_is_unique_on_create_and_edit_with_exact_error_message(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $existing = User::factory()->create([
            'email' => 'ya-existe@example.com',
            'role' => User::ROLE_USER,
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'email' => 'usuario-editado@example.com',
            'role' => User::ROLE_USER,
            'extra_role' => null,
            'is_active' => true,
        ]);

        Livewire::actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Nuevo usuario')
            ->set('data.email', $existing->email)
            ->set('data.company_entry_date', '2024-01-02')
            ->set('data.job_position', 'Comercial')
            ->set('data.role', User::ROLE_USER)
            ->call('create')
            ->assertHasFormErrors(['email'])
            ->assertSee('Este correo ya está en uso');

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->set('data.email', $user->email)
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->set('data.email', 'correo-disponible@example.com')
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'correo-disponible@example.com',
        ]);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->set('data.email', $existing->email)
            ->call('save', false, false)
            ->assertHasFormErrors(['email'])
            ->assertSee('Este correo ya está en uso');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'correo-disponible@example.com',
        ]);
    }

    public function test_duplicate_email_does_not_apply_delegation_or_role_changes(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $existing = User::factory()->create(['email' => 'ocupado@example.com']);
        $oldDealership = Dealership::factory()->create();
        $newDealership = Dealership::factory()->create();
        $user = User::factory()->create([
            'email' => 'sin-cambios@example.com',
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
            'salesforce_user_id' => 'SF-SIN-CAMBIOS-001',
            'dealership_id' => $oldDealership->id,
            'dealership' => $oldDealership->name,
            'is_active' => true,
        ]);
        $user->functionalRoles()->create(['role_key' => User::ROLE_MARKETING]);

        Livewire::actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->set('data.email', $existing->email)
            ->set('data.dealership_id', $newDealership->id)
            ->set('data.extra_roles', [User::ROLE_CALL_CENTER])
            ->set('data.salesforce_user_id', 'SF-SIN-CAMBIOS-001')
            ->call('save', false, false)
            ->assertHasFormErrors(['email']);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'sin-cambios@example.com',
            'dealership_id' => $oldDealership->id,
            'extra_role' => User::ROLE_MARKETING,
        ]);
        $this->assertSame([User::ROLE_MARKETING], $user->fresh()->functionalRoleKeys());
    }
}
