<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\MotorflashMessageErrorsPage;
use App\Filament\Pages\AdminPermissionsPage;
use App\Filament\Widgets\AdminOverviewWidget;
use App\Filament\Widgets\MotorflashMessageErrorsOverviewWidget;
use App\Models\AdminPermissionGrant;
use App\Models\MotorflashCommercialErrorEvent;
use App\Models\MotorflashCommercialErrorGroup;
use App\Models\MotorflashLineIncident;
use App\Models\MotorflashLineReportReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Livewire\Livewire;

class MotorflashMessageErrorsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_view_permission_controls_dashboard_card_and_page_access(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);

        $this->actingAs($user)
            ->get('/backoffice')
            ->assertForbidden();

        $this->grant($user, 'motorflash-message-errors.view');

        $this->get('/backoffice')
            ->assertOk()
            ->assertSee('Motorflash Message')
            ->assertSee('Errores IT')
            ->assertSee('#85C86D')
            ->assertSee('Estado: Pendiente de integración')
            ->assertDontSee('data-count-up-value="Pendiente de integración"', false)
            ->assertDontSee('Resumen general')
            ->assertDontSee('Usuarios activos')
            ->assertDontSee('Grupos activos')
            ->assertDontSee('Delegaciones activas')
            ->assertDontSee('Incidencias resueltas');

        $this->assertFalse(AdminOverviewWidget::canView());

        $this->get(MotorflashMessageErrorsPage::getUrl())
            ->assertOk()
            ->assertSee('Líneas desconectadas de Meta')
            ->assertSee('Pendiente de integración')
            ->assertSee('Escritorio')
            ->assertDontSee('Recibido');
    }

    public function test_processed_report_shows_zero_when_there_are_no_open_line_errors(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'motorflash-message-errors.view');
        MotorflashLineReportReceipt::query()->create([
            'fingerprint' => str_repeat('a', 64),
            'total_lines' => 62,
            'problem_lines' => 0,
            'original_subject' => '[ESTADO LINEAS] 0 de 62 líneas con problemas',
            'received_at' => now(),
        ]);

        Livewire::actingAs($user);

        Livewire::test(MotorflashMessageErrorsOverviewWidget::class)
            ->assertSee('0')
            ->assertDontSee('Pendiente de integración')
            ->assertDontSee('N/D');
    }

    public function test_processed_report_shows_distinct_active_line_count(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'motorflash-message-errors.view');

        MotorflashLineReportReceipt::query()->create([
            'fingerprint' => str_repeat('b', 64),
            'total_lines' => 62,
            'problem_lines' => 2,
            'original_subject' => '[ESTADO LINEAS] 2 de 62 líneas con problemas',
            'received_at' => now(),
        ]);
        foreach ([
            ['error_type' => MotorflashLineIncident::TYPE_META_LINE_DISCONNECTED, 'phone_normalized' => '34600000001', 'phone_original' => '+34600000001', 'status' => 'open'],
            ['error_type' => MotorflashLineIncident::TYPE_META_LINE_DISCONNECTED, 'phone_normalized' => '34600000002', 'phone_original' => '+34600000002', 'status' => 'open'],
            ['error_type' => MotorflashLineIncident::TYPE_META_LINE_DISCONNECTED, 'phone_normalized' => '34600000003', 'phone_original' => '+34600000003', 'status' => 'closed'],
        ] as $incident) {
            MotorflashLineIncident::query()->create($incident);
        }

        Livewire::actingAs($user);

        Livewire::test(MotorflashMessageErrorsOverviewWidget::class)
            ->assertSee('2')
            ->assertDontSee('Pendiente de integración')
            ->assertDontSee('N/D');
    }

    public function test_dashboard_sums_active_motorflash_groups_and_ignores_repeated_events(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'motorflash-message-errors.view');

        MotorflashLineReportReceipt::query()->create([
            'fingerprint' => str_repeat('d', 64),
            'total_lines' => 62,
            'problem_lines' => 2,
            'original_subject' => '[ESTADO LINEAS] 2 de 62 líneas con problemas',
            'received_at' => now(),
        ]);
        foreach ([
            ['error_type' => MotorflashLineIncident::TYPE_META_LINE_DISCONNECTED, 'phone_normalized' => '34600000011', 'phone_original' => '+34600000011', 'status' => 'open'],
            ['error_type' => MotorflashLineIncident::TYPE_META_LINE_DISCONNECTED, 'phone_normalized' => '34600000012', 'phone_original' => '+34600000012', 'status' => 'open'],
        ] as $incident) {
            MotorflashLineIncident::query()->create($incident);
        }
        MotorflashCommercialErrorGroup::query()->create([
            'error_type' => MotorflashCommercialErrorEvent::TYPE_COMMERCIAL_NOT_FOUND_IN_SALESFORCE,
            'searched_email_normalized' => 'sales@example.com',
            'status' => MotorflashCommercialErrorGroup::STATUS_OPEN,
        ]);
        foreach ([
            [
                'error_type' => MotorflashCommercialErrorEvent::TYPE_COMMERCIAL_NOT_FOUND_IN_SALESFORCE,
                'searched_email' => 'sales@example.com',
                'searched_email_normalized' => 'sales@example.com',
                'occurred_at' => now()->subMinute(),
                'source_event_id' => 'motorflash-1',
                'source_workflow' => MotorflashCommercialErrorEvent::SOURCE_WORKFLOW_N8N,
            ],
            [
                'error_type' => MotorflashCommercialErrorEvent::TYPE_COMMERCIAL_NOT_FOUND_IN_SALESFORCE,
                'searched_email' => 'SALES@EXAMPLE.COM',
                'searched_email_normalized' => 'sales@example.com',
                'occurred_at' => now(),
                'source_event_id' => 'motorflash-2',
                'source_workflow' => MotorflashCommercialErrorEvent::SOURCE_WORKFLOW_N8N,
            ],
        ] as $event) {
            MotorflashCommercialErrorEvent::query()->create($event);
        }

        Livewire::actingAs($user);

        Livewire::test(MotorflashMessageErrorsOverviewWidget::class)
            ->assertSee('3')
            ->assertDontSee('Pendiente de integración')
            ->assertDontSee('N/D');
    }

    public function test_commercial_error_category_counts_one_visible_group_with_multiple_events(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'motorflash-message-errors.view');

        MotorflashCommercialErrorGroup::query()->create([
            'error_type' => MotorflashCommercialErrorEvent::TYPE_COMMERCIAL_NOT_FOUND_IN_SALESFORCE,
            'searched_email_normalized' => 'sales@example.com',
            'status' => MotorflashCommercialErrorGroup::STATUS_IN_PROCESS,
        ]);

        foreach (['commercial-1', 'commercial-2'] as $eventId) {
            MotorflashCommercialErrorEvent::query()->create([
                'error_type' => MotorflashCommercialErrorEvent::TYPE_COMMERCIAL_NOT_FOUND_IN_SALESFORCE,
                'searched_email' => 'sales@example.com',
                'searched_email_normalized' => 'sales@example.com',
                'occurred_at' => now(),
                'source_event_id' => $eventId,
                'source_workflow' => MotorflashCommercialErrorEvent::SOURCE_WORKFLOW_N8N,
            ]);
        }

        $category = Livewire::actingAs($user)
            ->test(MotorflashMessageErrorsPage::class)
            ->instance()
            ->commercialErrorsCategory();

        $this->assertSame(1, $category['count']);
    }

    public function test_processed_report_shows_nd_when_the_line_query_fails(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);
        $this->grant($user, 'motorflash-message-errors.view');
        MotorflashLineReportReceipt::query()->create([
            'fingerprint' => str_repeat('c', 64),
            'total_lines' => 62,
            'problem_lines' => 1,
            'original_subject' => '[ESTADO LINEAS] 1 de 62 líneas con problemas',
            'received_at' => now(),
        ]);
        Schema::dropIfExists('motorflash_line_incidents');

        Livewire::actingAs($user);

        Livewire::test(MotorflashMessageErrorsOverviewWidget::class)
            ->assertSee('N/D')
            ->assertDontSee('Pendiente de integración');
    }

    public function test_manage_permission_is_separate_and_controls_mutating_actions(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'is_active' => true]);

        $this->grant($user, 'motorflash-message-errors.view');

        $this->assertTrue(app_user_has_admin_permission($user, 'motorflash-message-errors.view'));
        $this->assertFalse(app_user_has_admin_permission($user, 'motorflash-message-errors.manage'));

        $this->actingAs($user)
            ->get(MotorflashMessageErrorsPage::getUrl())
            ->assertOk();

        $this->grant($user, 'motorflash-message-errors.manage');

        $this->assertTrue(app_user_has_admin_permission($user, 'motorflash-message-errors.manage'));
    }

    public function test_permissions_are_grouped_under_errores_it_without_changing_keys(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        Livewire::actingAs($admin);

        $groups = Livewire::test(AdminPermissionsPage::class)->instance()->permissionGroups();
        $permissions = collect($groups['Errores IT'])->keyBy('key');

        $this->assertSame([
            'app-hr-motor-errors.view',
            'enreach-errors.manage',
            'enreach-errors.view',
            'motorflash-message-errors.manage',
            'motorflash-message-errors.view',
        ], $permissions->keys()->sort()->values()->all());
        $this->assertSame('Consultar errores de Motorflash Message', $permissions['motorflash-message-errors.view']['label']);
        $this->assertSame('Gestionar errores de Motorflash Message', $permissions['motorflash-message-errors.manage']['label']);
        $this->assertSame('Consultar errores de Enreach', $permissions['enreach-errors.view']['label']);
        $this->assertSame('Gestionar errores de Enreach', $permissions['enreach-errors.manage']['label']);
        $this->assertSame('Consultar errores de APP HR Motor', $permissions['app-hr-motor-errors.view']['label']);
    }

    private function grant(User $user, string $permissionKey): void
    {
        AdminPermissionGrant::query()->create([
            'permission_key' => $permissionKey,
            'user_id' => $user->id,
            'group_id' => null,
            'group_role' => null,
            'is_revoked' => false,
            'granted_by_user_id' => null,
        ]);
    }
}
