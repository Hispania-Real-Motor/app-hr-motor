<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\AppHrMotorErrorsPage;
use App\Filament\Pages\AppHrMotorSalesforceUserErrorDetailsPage;
use App\Filament\Pages\AppHrMotorSalesforceUserErrorsPage;
use App\Filament\Pages\AppHrMotorUsersWithoutSalesforceIdPage;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\MotorflashMessageErrorsOverviewWidget;
use App\Models\AdminPermissionGrant;
use App\Models\EnreachCallAudit;
use App\Models\EnreachCallTranscription;
use App\Models\User;
use App\Services\AppHrMotorErrorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class AppHrMotorErrorsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['database.connections.enreach_ai' => config('database.connections.sqlite')]);

        Schema::connection('enreach_ai')->create('enreach_call_transcriptions', function ($table): void {
            $table->id();
            $table->string('salesforce_task_id')->nullable();
            $table->string('call_puid')->nullable();
            $table->text('transcript_text')->nullable();
            $table->json('transcript_raw')->nullable();
            $table->boolean('audited_by_ai')->default(false);
            $table->timestamps();
        });

        Schema::connection('enreach_ai')->create('enreach_call_audits', function ($table): void {
            $table->id();
            $table->foreignId('transcription_id')->unique();
            $table->json('audit_result')->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->string('rules_version')->nullable();
            $table->string('evaluator_version')->nullable();
            $table->timestamps();
        });
    }

    public function test_general_permission_protects_platform_category_and_direct_urls(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);

        $this->actingAs($user)->get('/backoffice')->assertForbidden();
        $this->actingAs($user)->get(AppHrMotorErrorsPage::getUrl())->assertForbidden();
        $this->actingAs($user)->get(AppHrMotorSalesforceUserErrorsPage::getUrl())->assertForbidden();

        $this->grant($user, 'app-hr-motor-errors.view');

        $this->actingAs($user)->get(AppHrMotorErrorsPage::getUrl())->assertOk()->assertSee('APP HR Motor');
        $this->actingAs($user)->get(AppHrMotorSalesforceUserErrorsPage::getUrl())->assertOk();
    }

    public function test_dashboard_and_grouped_table_count_distinct_unresolved_ids_only(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'app-hr-motor-errors.view');

        foreach (['SF-MISSING-1', 'SF-MISSING-1', 'SF-MISSING-1', 'SF-MISSING-2'] as $index => $employeeId) {
            $this->createAudit($employeeId, 'PUID-MISSING-' . $index);
        }

        $resolvedDisabled = User::factory()->create([
            'role' => User::ROLE_USER,
            'salesforce_user_id' => 'SF-RESOLVED-DISABLED',
            'is_active' => false,
            'disabled_at' => now(),
        ]);
        $this->createAudit($resolvedDisabled->salesforce_user_id, 'PUID-RESOLVED');

        Livewire::actingAs($user);

        Livewire::test(MotorflashMessageErrorsOverviewWidget::class)
            ->assertSee('APP HR Motor')
            ->assertSee('2');

        $this->actingAs($user)
            ->get(AppHrMotorSalesforceUserErrorsPage::getUrl())
            ->assertOk()
            ->assertSee('SF-MISSING-1')
            ->assertSee('SF-MISSING-2')
            ->assertSee('3')
            ->assertDontSee('SF-RESOLVED-DISABLED')
            ->assertSee(AppHrMotorSalesforceUserErrorDetailsPage::getUrl(['employee_id' => 'SF-MISSING-1']), false);

        $component = Livewire::test(AppHrMotorSalesforceUserErrorsPage::class);
        $query = $component->instance()->getFilteredSortedTableQuery();
        $orders = collect($query->getQuery()->orders)->pluck('column')->all();

        $this->assertCount(2, $query->get()->all());
        $this->assertSame(['last_audit_at', 'employee_id'], $orders);
        $this->assertNotContains('enreach_call_audits.id', $orders);
    }

    public function test_resolved_salesforce_id_disappears_and_audit_details_still_require_call_audit_permission(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'app-hr-motor-errors.view');
        $audit = $this->createAudit('SF-WILL-RESOLVE', 'PUID-WILL-RESOLVE');

        $this->actingAs($user)
            ->get(AppHrMotorSalesforceUserErrorDetailsPage::getUrl(['employee_id' => 'SF-WILL-RESOLVE']))
            ->assertOk()
            ->assertSee('PUID-WILL-RESOLVE')
            ->assertDontSee(route('call-audits.show', $audit), false);

        $this->grant($user, 'call-audits.view');
        $this->actingAs($user)
            ->get(AppHrMotorSalesforceUserErrorDetailsPage::getUrl(['employee_id' => 'SF-WILL-RESOLVE']))
            ->assertOk()
            ->assertSee(route('call-audits.show', $audit), false);

        User::factory()->create([
            'role' => User::ROLE_USER,
            'salesforce_user_id' => 'SF-WILL-RESOLVE',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(AppHrMotorSalesforceUserErrorsPage::getUrl())
            ->assertOk()
            ->assertDontSee('SF-WILL-RESOLVE');
        $this->actingAs($user)
            ->get(AppHrMotorSalesforceUserErrorDetailsPage::getUrl(['employee_id' => 'SF-WILL-RESOLVE']))
            ->assertNotFound();
    }

    public function test_legacy_category_grants_are_migrated_to_the_general_permission(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'app-hr-motor-errors.unresolved-salesforce-users.view');

        $migration = require base_path('database/migrations/2026_12_01_000000_migrate_app_hr_motor_error_view_permission.php');
        $migration->up();

        $this->assertDatabaseMissing('admin_permission_grants', [
            'user_id' => $user->id,
            'permission_key' => 'app-hr-motor-errors.unresolved-salesforce-users.view',
        ]);
        $this->assertDatabaseHas('admin_permission_grants', [
            'user_id' => $user->id,
            'permission_key' => 'app-hr-motor-errors.view',
            'is_revoked' => false,
        ]);
        $this->assertTrue(app_user_has_admin_permission($user->fresh(), 'app-hr-motor-errors.view'));
    }

    public function test_users_without_salesforce_id_are_grouped_once_and_edit_links_respect_user_permissions(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null, 'is_active' => true]);
        $this->grant($viewer, 'app-hr-motor-errors.view');

        $commercial = User::factory()->create([
            'name' => 'Comercial sin ID',
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_COMMERCIAL,
            'salesforce_user_id' => null,
            'is_active' => true,
        ]);
        User::factory()->create([
            'name' => 'Jefe de tienda sin ID',
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_STORE_MANAGER,
            'salesforce_user_id' => '   ',
            'is_active' => false,
        ]);
        User::factory()->create([
            'name' => 'Call Center con dos coincidencias',
            'role' => User::ROLE_COMMERCIAL,
            'extra_role' => User::ROLE_CALL_CENTER,
            'salesforce_user_id' => '',
            'is_active' => true,
        ]);
        User::factory()->create([
            'name' => 'Marketing sin ID',
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_MARKETING,
            'salesforce_user_id' => null,
        ]);

        $this->actingAs($viewer)
            ->get(AppHrMotorErrorsPage::getUrl())
            ->assertOk()
            ->assertSee('Usuarios sin ID de Salesforce')
            ->assertSee('2');

        $this->actingAs($viewer)
            ->get(AppHrMotorUsersWithoutSalesforceIdPage::getUrl())
            ->assertOk()
            ->assertSee('Comercial sin ID')
            ->assertSee('Call Center con dos coincidencias')
            ->assertSee('Comercial')
            ->assertSee('Call Center')
            ->assertDontSee('Jefe de tienda sin ID')
            ->assertDontSee('Estado')
            ->assertDontSee(UserResource::getUrl('edit', ['record' => $commercial]), false);

        $this->grant($viewer, 'users.manage');

        $this->actingAs($viewer)
            ->get(AppHrMotorUsersWithoutSalesforceIdPage::getUrl())
            ->assertSee(UserResource::getUrl('edit', ['record' => $commercial]), false);

        $storeManager = User::query()->where('extra_role', User::ROLE_STORE_MANAGER)->firstOrFail();
        $storeManager->update(['is_active' => true]);

        $this->actingAs($viewer)
            ->get(AppHrMotorUsersWithoutSalesforceIdPage::getUrl())
            ->assertSee('Jefe de tienda sin ID');

        $this->assertSame(3, app(AppHrMotorErrorService::class)->usersWithoutSalesforceIdCount());

        $storeManager->update(['is_active' => false]);

        $this->actingAs($viewer)
            ->get(AppHrMotorUsersWithoutSalesforceIdPage::getUrl())
            ->assertDontSee('Jefe de tienda sin ID');
        $this->assertSame(2, app(AppHrMotorErrorService::class)->usersWithoutSalesforceIdCount());

        $storeManager->update(['is_active' => true]);

        $this->actingAs($viewer)
            ->get(AppHrMotorUsersWithoutSalesforceIdPage::getUrl())
            ->assertSee('Jefe de tienda sin ID');

        $commercial->update(['salesforce_user_id' => 'SF-RESOLVED-USER']);

        $this->actingAs($viewer)
            ->get(AppHrMotorUsersWithoutSalesforceIdPage::getUrl())
            ->assertDontSee('Comercial sin ID');

        $this->assertSame(2, app(AppHrMotorErrorService::class)->usersWithoutSalesforceIdCount());
    }

    private function createAudit(string $employeeId, string $puid): EnreachCallAudit
    {
        $transcription = EnreachCallTranscription::query()->create([
            'salesforce_task_id' => 'TASK-' . $puid,
            'call_puid' => $puid,
            'audited_by_ai' => true,
        ]);

        return EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'audit_result' => ['attribution' => ['employeeId' => $employeeId]],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grant(User $user, string $permission): void
    {
        AdminPermissionGrant::query()->create([
            'permission_key' => $permission,
            'user_id' => $user->id,
            'group_id' => null,
            'group_role' => null,
            'is_revoked' => false,
            'granted_by_user_id' => null,
        ]);
    }
}
