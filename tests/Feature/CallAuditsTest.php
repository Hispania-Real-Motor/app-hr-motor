<?php

namespace Tests\Feature;

use App\Models\AdminPermissionGrant;
use App\Models\EnreachCallAudit;
use App\Models\EnreachCallTranscription;
use App\Models\Dealership;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CallAuditsTest extends TestCase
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

    public function test_permission_controls_normal_navigation_and_direct_list_and_detail_access(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $transcription = $this->createTranscription('PUID-DENIED');
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'score' => 0,
            'audit_result' => ['evaluation' => []],
        ]);

        $this->actingAs($user)->get(route('call-audits.index'))->assertForbidden();
        $this->actingAs($user)->get(route('call-audits.dashboard'))->assertForbidden();
        $this->actingAs($user)->get(route('call-audits.show', $audit))->assertForbidden();
        $this->assertStringNotContainsString('Auditorías IA de llamadas', view('components.layout.navbar')->render());

        $this->grant($user);

        $this->get('/backoffice')->assertForbidden();
        $this->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('Panel de auditorías IA de llamadas')
            ->assertSee('Ver todas las llamadas');
        $this->get(route('call-audits.index'))->assertOk()->assertSee('PUID-DENIED');
        $this->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('0/10')
            ->assertDontSee('Sin nota')
            ->assertSee('Transcripción completa')
            ->assertSeeInOrder([
                'Resumen de la llamada',
                'Fortalezas',
                'Mejoras',
                'Plan de acción',
                'Transcripción completa',
                'Información técnica',
                'Criterios de evaluación',
            ]);
        $this->assertStringContainsString('Auditorías IA de llamadas', view('components.layout.navbar')->render());
    }

    public function test_dashboard_aggregates_visible_audits_including_zero_score_and_unscored_coverage(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        $zero = $this->createTranscription('PUID-DASH-ZERO');
        EnreachCallAudit::query()->create([
            'transcription_id' => $zero->id,
            'score' => 0,
            'audit_result' => [
                'requiresListening' => true,
                'score' => ['cobertura' => 50],
            ],
        ]);

        $scored = $this->createTranscription('PUID-DASH-SCORED');
        EnreachCallAudit::query()->create([
            'transcription_id' => $scored->id,
            'score' => 8,
            'audit_result' => [
                'requiresListening' => false,
                'score' => ['cobertura' => 80],
            ],
        ]);

        $withoutScore = $this->createTranscription('PUID-DASH-NO-SCORE');
        EnreachCallAudit::query()->create([
            'transcription_id' => $withoutScore->id,
            'score' => null,
            'audit_result' => ['score' => ['cobertura' => 90]],
        ]);

        $fallbackListening = $this->createTranscription('PUID-DASH-FALLBACK-LISTENING');
        EnreachCallAudit::query()->create([
            'transcription_id' => $fallbackListening->id,
            'score' => null,
            'audit_result' => ['score' => ['requiereEscucha' => true]],
        ]);

        $notAudited = $this->createTranscription('PUID-DASH-NOT-AUDITED', false);
        EnreachCallAudit::query()->create([
            'transcription_id' => $notAudited->id,
            'score' => 10,
            'audit_result' => ['requiresListening' => true, 'score' => ['cobertura' => 100]],
        ]);

        $dashboardResponse = $this->actingAs($user)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('0,0')
            ->assertSee('2')
            ->assertSee('73,3%')
            ->assertSee('2')
            ->assertSee(route('call-audits.index'), false);

        $this->assertLinkHasQuery($dashboardResponse, route('call-audits.index', ['score_filter' => 'with_score']), ['score_filter' => 'with_score']);
        $this->assertLinkHasQuery($dashboardResponse, route('call-audits.index', ['requires_listening' => '1']), ['requires_listening' => '1']);

        $this->get(route('call-audits.index', ['score_filter' => 'with_score']))
            ->assertOk()
            ->assertSee('2 resultado(s) disponible(s).')
            ->assertSee('option value="with_score" selected', false);
        $this->get(route('call-audits.index', ['requires_listening' => '1']))
            ->assertOk()
            ->assertSee('2 resultado(s) disponible(s).')
            ->assertSee('name="requires_listening" value="1" data-live-filter="change" checked', false);
    }

    public function test_dashboard_call_type_chart_counts_visible_calls_including_historical_classifications_and_zone_filter(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $zone = Zone::query()->create(['name' => 'Zona Tipologías']);
        $dealership = Dealership::factory()->create(['zone_id' => $zone->id]);
        $commercial = User::factory()->create([
            'salesforce_user_id' => 'SF-TIPOLOGIAS',
            'dealership_id' => $dealership->id,
        ]);

        $createCall = function (string $puid, ?string $motivo, string $rulesVersion, ?string $employeeId = null): void {
            $transcription = $this->createTranscription($puid);
            $transcription->forceFill([
                'transcript_raw' => [
                    '_hrmotor_classification' => [
                        'motivo' => $motivo,
                        'intencion' => null,
                        'esLlamadaPrueba' => null,
                    ],
                ],
            ])->save();
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'rules_version' => $rulesVersion,
                'audit_result' => $employeeId === null ? [] : ['attribution' => ['employeeId' => $employeeId]],
            ]);
        };

        $createCall('PUID-TIPO-VENTA', 'Venta', 'llamadas-tipologia-v1-20261204', 'SF-TIPOLOGIAS');
        $createCall('PUID-TIPO-HISTORICA', 'Postventa', 'llamadas-tipologia-salesforce-v1-20261204', 'SF-TIPOLOGIAS');
        $createCall('PUID-TIPO-SIN-CLASIFICAR', null, 'llamadas-tipologia-salesforce-v1-20261204', 'SF-FUERA-ZONA');

        $global = $this->actingAs($viewer)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('Llamadas por tipo')
            ->assertSee('Venta')
            ->assertSee('Postventa')
            ->assertSee('Sin clasificar')
            ->assertSee('1 · 33,3%', false);
        $this->assertSame(1, preg_match_all('/<div[^>]*data-call-audits-call-type-body/', (string) $global->getContent()));

        $this->get(route('call-audits.dashboard', ['zone_id' => $zone->id]))
            ->assertOk()
            ->assertSee('Llamadas por tipo')
            ->assertSee('2 llamadas en total')
            ->assertSee('Venta')
            ->assertSee('Postventa')
            ->assertDontSee('Sin clasificar');
    }

    public function test_dashboard_user_type_filter_scopes_metrics_and_hides_only_territorial_comparisons_for_call_center(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $commercial = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_COMMERCIAL,
            'salesforce_user_id' => 'SF-USER-TYPE-COMMERCIAL',
        ]);
        $callCenter = User::factory()->create([
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_CALL_CENTER,
            'salesforce_user_id' => 'SF-USER-TYPE-CALL-CENTER',
        ]);

        foreach ([
            ['puid' => 'PUID-USER-TYPE-COMMERCIAL', 'employeeId' => $commercial->salesforce_user_id, 'motivo' => 'Venta'],
            ['puid' => 'PUID-USER-TYPE-CALL-CENTER', 'employeeId' => $callCenter->salesforce_user_id, 'motivo' => 'Postventa'],
        ] as $item) {
            $transcription = $this->createTranscription($item['puid']);
            $transcription->forceFill([
                'transcript_raw' => ['_hrmotor_classification' => ['motivo' => $item['motivo']]],
            ])->save();
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'audit_result' => ['attribution' => ['employeeId' => $item['employeeId']]],
            ]);
        }

        $this->actingAs($viewer)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('Comerciales')
            ->assertSee('1 llamada en total')
            ->assertSee('Venta')
            ->assertDontSee('Postventa');

        $this->get(route('call-audits.dashboard', ['user_type' => 'call_center']))
            ->assertOk()
            ->assertSee('Call Center')
            ->assertSee('1 llamada en total')
            ->assertSee('Postventa')
            ->assertDontSee('Venta')
            ->assertDontSee('Comparativa territorial')
            ->assertDontSee('Ranking de delegaciones')
            ->assertDontSee('Matriz de cumplimiento por zona');

        $this->get(route('call-audits.dashboard', ['user_type' => 'all']))
            ->assertOk()
            ->assertSee('Toda la empresa')
            ->assertSee('2 llamadas en total')
            ->assertSee('Venta')
            ->assertSee('Postventa')
            ->assertSee('Comparativa territorial')
            ->assertSee('Ranking de delegaciones')
            ->assertSee('Matriz de cumplimiento por zona');

        $this->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('option value="all" selected', false)
            ->assertSee('PUID-USER-TYPE-COMMERCIAL')
            ->assertSee('PUID-USER-TYPE-CALL-CENTER');

        $this->get(route('call-audits.index', ['user_type' => 'commercials']))
            ->assertOk()
            ->assertSee('option value="commercials" selected', false)
            ->assertSee('PUID-USER-TYPE-COMMERCIAL')
            ->assertDontSee('PUID-USER-TYPE-CALL-CENTER');

        $this->getJson(route('call-audits.index', ['user_type' => 'call_center', 'ajax' => 1]))
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_dashboard_date_range_defaults_to_thirty_days_and_rejects_invalid_ranges(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $today = \Carbon\CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $defaultFrom = $today->subDays(29);

        $insideStart = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-DATE-START')->id,
            'score' => 6,
            'audit_result' => [],
        ]);
        $insideStart->forceFill(['created_at' => $defaultFrom->setTimezone('UTC')->format('Y-m-d H:i:s')])->save();

        $insideEnd = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-DATE-END')->id,
            'score' => 8,
            'audit_result' => [],
        ]);
        $insideEnd->forceFill(['created_at' => $today->addDay()->subSecond()->setTimezone('UTC')->format('Y-m-d H:i:s')])->save();

        $outside = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-DATE-OUTSIDE')->id,
            'score' => 10,
            'audit_result' => [],
        ]);
        $outside->forceFill(['created_at' => $defaultFrom->subSecond()->setTimezone('UTC')->format('Y-m-d H:i:s')])->save();

        $this->actingAs($user)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('value="' . $defaultFrom->toDateString() . '"', false)
            ->assertSee('value="' . $today->toDateString() . '"', false)
            ->assertSee('7,0');

        $this->getJson(route('call-audits.dashboard', [
            'date_from' => $today->toDateString(),
            'date_to' => $defaultFrom->toDateString(),
            'ajax' => 1,
        ]))->assertStatus(422);
    }

    public function test_dashboard_zone_scope_updates_cards_and_preserves_zone_in_list_links(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);

        $north = Zone::query()->create(['name' => 'Zona Panel Norte']);
        $south = Zone::query()->create(['name' => 'Zona Panel Sur']);
        $northDealership = Dealership::factory()->create(['zone_id' => $north->id]);
        $southDealership = Dealership::factory()->create(['zone_id' => $south->id]);
        $northCommercial = User::factory()->create([
            'salesforce_user_id' => 'SF-PANEL-NORTH',
            'dealership_id' => $northDealership->id,
        ]);
        $southCommercial = User::factory()->create([
            'salesforce_user_id' => 'SF-PANEL-SOUTH',
            'dealership_id' => $southDealership->id,
        ]);

        $northTranscription = $this->createTranscription('PUID-PANEL-NORTH');
        EnreachCallAudit::query()->create([
            'transcription_id' => $northTranscription->id,
            'score' => 0,
            'audit_result' => [
                'attribution' => ['employeeId' => $northCommercial->salesforce_user_id],
                'requiresListening' => true,
                'score' => ['cobertura' => 40],
            ],
        ]);
        $southTranscription = $this->createTranscription('PUID-PANEL-SOUTH');
        EnreachCallAudit::query()->create([
            'transcription_id' => $southTranscription->id,
            'score' => 8,
            'audit_result' => [
                'attribution' => ['employeeId' => $southCommercial->salesforce_user_id],
                'requiresListening' => false,
                'score' => ['cobertura' => 80],
            ],
        ]);

        $zoneQuery = ['zone_id' => $north->id];
        $response = $this->actingAs($viewer)->get(route('call-audits.dashboard', $zoneQuery));

        $response->assertOk()
            ->assertSee('0,0')
            ->assertSee('40,0%')
            ->assertSee('option value="' . $north->id . '" selected', false);
        $this->assertLinkHasQuery($response, route('call-audits.index', $zoneQuery), $zoneQuery);
        $this->assertLinkHasQuery($response, route('call-audits.index', array_merge($zoneQuery, ['score_filter' => 'with_score'])), $zoneQuery + ['score_filter' => 'with_score']);
        $this->assertLinkHasQuery($response, route('call-audits.index', array_merge($zoneQuery, ['requires_listening' => '1'])), $zoneQuery + ['requires_listening' => '1']);

        $this->get(route('call-audits.index', $zoneQuery + ['score_filter' => 'with_score']))
            ->assertOk()
            ->assertSee('1 resultado(s) disponible(s).');
        $this->get(route('call-audits.index', $zoneQuery + ['requires_listening' => '1']))
            ->assertOk()
            ->assertSee('1 resultado(s) disponible(s).');

        $this->getJson(route('call-audits.dashboard', $zoneQuery + ['ajax' => 1]))
            ->assertOk()
            ->assertJsonStructure(['html'])
            ->assertJsonPath('html', fn (string $html): bool => str_contains($html, 'Zona Panel Norte')
                && str_contains($html, 'option value="' . $north->id . '" selected'));
    }

    public function test_dashboard_territorial_comparison_aggregates_scores_by_zone_and_excludes_nulls(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);

        $zoneWithZero = Zone::query()->create(['name' => 'Zona Chart Cero']);
        $zoneWithScore = Zone::query()->create(['name' => 'Zona Chart Alta']);
        $zoneWithoutData = Zone::query()->create(['name' => 'Zona Chart Sin Datos']);
        $zeroDealership = Dealership::factory()->create(['zone_id' => $zoneWithZero->id]);
        $scoreDealership = Dealership::factory()->create(['zone_id' => $zoneWithScore->id]);
        $zeroCommercial = User::factory()->create([
            'salesforce_user_id' => 'SF-CHART-ZERO',
            'dealership_id' => $zeroDealership->id,
        ]);
        $scoreCommercial = User::factory()->create([
            'salesforce_user_id' => 'SF-CHART-HIGH',
            'dealership_id' => $scoreDealership->id,
        ]);

        $zeroAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CHART-ZERO')->id,
            'score' => 0,
            'audit_result' => ['attribution' => ['employeeId' => $zeroCommercial->salesforce_user_id]],
        ]);
        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CHART-NULL')->id,
            'score' => null,
            'audit_result' => ['attribution' => ['employeeId' => $zeroCommercial->salesforce_user_id]],
        ]);
        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CHART-HIGH')->id,
            'score' => 8,
            'audit_result' => ['attribution' => ['employeeId' => $scoreCommercial->salesforce_user_id]],
        ]);

        $response = $this->actingAs($viewer)->get(route('call-audits.dashboard'));

        $response->assertOk()
            ->assertSee('Comparativa territorial')
            ->assertSee('0,0/10')
            ->assertSee('8,0/10')
            ->assertSee('1 auditoría')
            ->assertSee('Zona Chart Sin Datos')
            ->assertSee('Sin datos')
            ->assertSee('data-call-audits-territorial-body', false)
            ->assertSeeInOrder(['Zona Chart Alta', 'Zona Chart Cero', 'Zona Chart Sin Datos']);

        $this->assertNotNull($zeroAudit->id);
    }

    public function test_territorial_comparison_accumulates_audit_counts_and_uses_weighted_score_average(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $zone = Zone::query()->create(['name' => 'Zona Conciliación']);
        $dealership = Dealership::factory()->create(['zone_id' => $zone->id]);
        $commercialA = User::factory()->create(['salesforce_user_id' => 'SF-CONCILIATION-A', 'dealership_id' => $dealership->id]);
        $commercialB = User::factory()->create(['salesforce_user_id' => 'SF-CONCILIATION-B', 'dealership_id' => $dealership->id]);

        foreach (array_fill(0, 8, [$commercialA->salesforce_user_id, 8]) as $index => [$employeeId, $score]) {
            EnreachCallAudit::query()->create([
                'transcription_id' => $this->createTranscription('PUID-CONCILIATION-A-' . $index)->id,
                'score' => $score,
                'audit_result' => ['attribution' => ['employeeId' => $employeeId]],
            ]);
        }

        foreach (array_fill(0, 3, [$commercialB->salesforce_user_id, 6]) as $index => [$employeeId, $score]) {
            EnreachCallAudit::query()->create([
                'transcription_id' => $this->createTranscription('PUID-CONCILIATION-B-' . $index)->id,
                'score' => $score,
                'audit_result' => ['attribution' => ['employeeId' => $employeeId]],
            ]);
        }

        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CONCILIATION-UNRESOLVED-ZERO')->id,
            'score' => 0,
            'audit_result' => [],
        ]);
        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CONCILIATION-UNRESOLVED-NULL')->id,
            'score' => null,
            'audit_result' => [],
        ]);

        $this->actingAs($viewer)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('11 auditorías con nota')
            ->assertSee('7,5/10')
            ->assertSee('data-count-up-final="12"', false);
    }

    public function test_dashboard_score_evolution_has_six_months_target_zero_and_selected_zone_series(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $zone = Zone::query()->create(['name' => 'Zona Evolución']);
        $dealership = Dealership::factory()->create(['zone_id' => $zone->id]);
        $commercial = User::factory()->create([
            'salesforce_user_id' => 'SF-EVOLUTION',
            'dealership_id' => $dealership->id,
        ]);
        $now = \Carbon\CarbonImmutable::now(config('app.timezone'))->startOfMonth();

        $this->createEvolutionAudit($commercial->salesforce_user_id, 0, $now->subMonths(5));
        $this->createEvolutionAudit($commercial->salesforce_user_id, 8, $now);
        $this->createEvolutionAudit($commercial->salesforce_user_id, null, $now->subMonths(2));

        $response = $this->actingAs($viewer)->get(route('call-audits.dashboard', ['zone_id' => $zone->id]));

        $html = $response->getContent();
        $response->assertOk()
            ->assertSee('Evolución de la nota media')
            ->assertSee('Media nacional')
            ->assertSee('Zona Evolución')
            ->assertSee('En curso')
            ->assertSee('Objetivo')
            ->assertSee('0,0/10')
            ->assertSee('viewBox="0 0 940 280"', false)
            ->assertSee('Media provisional', false);

        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $now->subMonths($offset);
            $monthsInSpanish = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
            $this->assertStringContainsString($monthsInSpanish[(int) $month->format('n')] . ' ' . $month->format('Y'), $html);
        }

        // The target has no markers; the two data series have two points each
        // because the month without a computable score remains a gap.
        preg_match('/<section data-call-audits-evolution.*?<\/section>/s', $html, $evolutionHtml);
        $this->assertSame(4, substr_count($evolutionHtml[0] ?? '', '<circle '));
    }

    public function test_unresolved_audit_counts_in_unfiltered_totals_and_national_evolution_but_not_selected_zone(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $zone = Zone::query()->create(['name' => 'Zona Resuelta Distinta']);
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-UNRESOLVED-NATIONAL')->id,
            'score' => 8.3,
            'audit_result' => [
                'attribution' => ['employeeId' => 'SF-NOT-IN-LOCAL-USERS'],
                'requiresListening' => true,
                'score' => ['cobertura' => 84],
            ],
        ]);

        $unfiltered = $this->actingAs($viewer)->get(route('call-audits.dashboard'));
        $unfilteredHtml = $unfiltered->getContent();
        $unfiltered->assertOk()
            ->assertSee('8,3')
            ->assertSee('84,0%')
            ->assertSee('Evolución de la nota media')
            ->assertSee('Media provisional · Media nacional: 8,3/10 · 1 auditoría computable', false);

        $this->get(route('call-audits.dashboard', ['zone_id' => $zone->id]))
            ->assertOk()
            ->assertSee('—')
            ->assertSee('0');
        $this->assertNotSame('', $unfilteredHtml);
        $this->assertNotNull($audit->id);
    }

    private function createEvolutionAudit(string $employeeId, ?int $score, \Carbon\CarbonImmutable $month): EnreachCallAudit
    {
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-EVOLUTION-' . uniqid())->id,
            'score' => $score,
            'audit_result' => ['attribution' => ['employeeId' => $employeeId]],
        ]);
        $audit->forceFill([
            'created_at' => $month->addDays(3)->setTimezone('UTC')->format('Y-m-d H:i:s'),
        ])->save();

        return $audit;
    }

    public function test_score_evolution_includes_audit_created_on_the_first_day_of_the_current_month(): void
    {
        $frozenNow = \Carbon\CarbonImmutable::parse('2026-12-01 12:00:00', config('app.timezone'));
        \Carbon\CarbonImmutable::setTestNow($frozenNow);

        try {
            $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
            $this->grant($viewer);
            $zone = Zone::query()->create(['name' => 'Zona Día Uno']);
            $dealership = Dealership::factory()->create(['zone_id' => $zone->id]);
            $commercial = User::factory()->create([
                'salesforce_user_id' => 'SF-FIRST-DAY',
                'dealership_id' => $dealership->id,
            ]);
            $audit = EnreachCallAudit::query()->create([
                'transcription_id' => $this->createTranscription('PUID-FIRST-DAY')->id,
                'score' => 6,
                'audit_result' => ['attribution' => ['employeeId' => $commercial->salesforce_user_id]],
            ]);
            $audit->forceFill([
                'created_at' => $frozenNow->subHour()->setTimezone('UTC')->format('Y-m-d H:i:s'),
            ])->save();

            $response = $this->actingAs($viewer)->get(route('call-audits.dashboard'));

            $response->assertOk()
            ->assertSee('dic 2026 · Media provisional · Media nacional: 6,0/10 · 1 auditoría computable', false);
            $this->assertNotNull($audit->id);
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_dashboard_delegation_ranking_aggregates_all_audits_and_supports_ajax_sorting(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $zone = Zone::query()->create(['name' => 'Zona Ranking']);
        $highDealership = Dealership::factory()->create(['name' => 'Delegación Alta', 'zone_id' => $zone->id]);
        $zeroDealership = Dealership::factory()->create(['name' => 'Delegación Cero', 'zone_id' => $zone->id]);
        Dealership::factory()->create(['name' => 'Delegación Vacía', 'zone_id' => $zone->id]);
        $highUser = User::factory()->create(['salesforce_user_id' => 'SF-RANK-HIGH', 'dealership_id' => $highDealership->id]);
        $zeroUser = User::factory()->create(['salesforce_user_id' => 'SF-RANK-ZERO', 'dealership_id' => $zeroDealership->id]);

        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-RANK-HIGH')->id,
            'score' => 10,
            'audit_result' => [
                'attribution' => ['employeeId' => $highUser->salesforce_user_id],
                'requiresListening' => true,
                'score' => ['cobertura' => 100],
            ],
        ]);
        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-RANK-ZERO')->id,
            'score' => 0,
            'audit_result' => [
                'attribution' => ['employeeId' => $zeroUser->salesforce_user_id],
                'score' => ['cobertura' => 0],
            ],
        ]);
        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-RANK-NULL')->id,
            'score' => null,
            'audit_result' => [
                'attribution' => ['employeeId' => $zeroUser->salesforce_user_id],
                'score' => [],
            ],
        ]);

        $response = $this->actingAs($viewer)->get(route('call-audits.dashboard', ['zone_id' => $zone->id]));

        $response->assertOk()
            ->assertSee('Ranking de delegaciones')
            ->assertSee('Mostrando 3 de 3 delegaciones')
            ->assertSee('10,0/10')
            ->assertSee('0,0/10')
            ->assertSee('100,0%')
            ->assertSee('Sin nota')
            ->assertSeeInOrder(['Delegación Alta', 'Delegación Cero', 'Delegación Vacía']);

        $this->getJson(route('call-audits.dashboard', [
            'zone_id' => $zone->id,
            'ranking_sort' => 'audits',
            'ranking_direction' => 'asc',
            'ajax' => 1,
        ]))
            ->assertOk()
            ->assertJsonPath('html', fn (string $html): bool => str_contains($html, 'Ranking de delegaciones')
                && str_contains($html, 'aria-sort="ascending"'));
    }

    public function test_delete_permission_controls_buttons_and_removes_audit_and_transcription(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-DELETE');
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'score' => 6,
            'audit_result' => [],
        ]);

        $this->actingAs($user)->get(route('call-audits.index'))
            ->assertOk()
            ->assertDontSee('Eliminar auditoría');
        $this->actingAs($user)->delete(route('call-audits.destroy', $audit))->assertForbidden();
        $this->assertTrue(EnreachCallAudit::query()->whereKey($audit->id)->exists());
        $this->assertTrue(EnreachCallTranscription::query()->whereKey($transcription->id)->exists());

        $this->grant($user, 'call-audits.delete');

        $this->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('Eliminar auditoría');
        $this->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('Eliminar auditoría');

        $this->delete(route('call-audits.destroy', $audit))
            ->assertRedirect(route('call-audits.index'))
            ->assertSessionHas('success');
        $this->assertFalse(EnreachCallAudit::query()->whereKey($audit->id)->exists());
        $this->assertFalse(EnreachCallTranscription::query()->whereKey($transcription->id)->exists());
    }

    public function test_list_filters_audited_transcriptions_and_distinguishes_null_score(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        $audited = $this->createTranscription('PUID-NULL', true);
        EnreachCallAudit::query()->create([
            'transcription_id' => $audited->id,
            'score' => null,
            'audit_result' => ['evaluation' => ['criteria' => [['name' => 'Escucha', 'score' => 0, 'justification' => 'Texto <script>']]], 'coverage' => 80],
        ]);
        $this->createTranscription('PUID-NOT-AUDITED', false);

        $this->actingAs($user)->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('PUID-NULL')
            ->assertSee('Sin nota')
            ->assertDontSee('PUID-NOT-AUDITED');
    }

    public function test_resolves_commercial_name_from_salesforce_employee_id_in_list_and_detail(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $commercial = User::factory()->create([
            'name' => 'Laura Comercial',
            'salesforce_user_id' => '005-COMMERCIAL-001',
        ]);
        $this->grant($user);

        $transcription = $this->createTranscription('PUID-COMMERCIAL');
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'score' => 8,
            'audit_result' => [
                'attribution' => [
                    'employeeId' => $commercial->salesforce_user_id,
                    'confirmed' => false,
                ],
            ],
        ]);

        $listResponse = $this->actingAs($user)->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('Laura Comercial')
            ->assertSee(route('users.show', $commercial), false)
            ->assertSee($commercial->avatar_url, false);
        preg_match('/<tbody.*?<\/tbody>/s', (string) $listResponse->getContent(), $tableBody);
        $this->assertStringNotContainsString('005-COMMERCIAL-001', $tableBody[0] ?? '');

        $this->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('Grabación de la llamada')
            ->assertSee(route('call-audits.recording', $audit), false)
            ->assertSee('Laura Comercial')
            ->assertSee('005-COMMERCIAL-001')
            ->assertDontSee('Atribución confirmada')
            ->assertDontSee('Calidad de fuente');
    }

    public function test_missing_commercial_mapping_uses_fallback_name(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        foreach ([
            ['puid' => 'PUID-MISSING-MAPPING', 'employeeId' => '005-COMMERCIAL-MISSING'],
            ['puid' => 'PUID-MISSING', 'employeeId' => null],
        ] as $item) {
            $transcription = $this->createTranscription($item['puid']);
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'audit_result' => $item['employeeId'] === null
                    ? []
                    : ['attribution' => ['employeeId' => $item['employeeId']]],
            ]);
        }

        $this->actingAs($user)->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('Comercial sin identificar');
    }

    public function test_recording_requires_the_call_audits_permission(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $transcription = $this->createTranscription('PUID-UNAUTHORIZED-RECORDING');
        $audit = EnreachCallAudit::query()->create(['transcription_id' => $transcription->id, 'audit_result' => []]);
        Http::fake();

        $this->actingAs($user)
            ->get(route('call-audits.recording', $audit))
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_recording_returns_streamed_audio_and_forwards_a_valid_range_without_exposing_credentials(): void
    {
        config([
            'services.enreach_recordings.username' => 'test-recordings-user',
            'services.enreach_recordings.password' => 'test-recordings-password',
        ]);
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-RANGE-001');
        $audit = EnreachCallAudit::query()->create(['transcription_id' => $transcription->id, 'audit_result' => []]);
        Http::fake(function ($request) {
            return Http::response(
                'fake-audio',
                206,
                [
                    'Content-Type' => 'audio/mpeg',
                    'Content-Length' => '10',
                    'Content-Range' => 'bytes 0-9/100',
                ],
            );
        });

        $response = $this->actingAs($user)
            ->withHeader('Range', 'bytes=0-9')
            ->get(route('call-audits.recording', $audit));

        $response->assertStatus(206)
            ->assertHeader('Content-Type', 'audio/mpeg')
            ->assertHeader('Content-Range', 'bytes 0-9/100')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('fake-audio', $response->streamedContent());
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://manager.masvoz.es/api/rs/call/detail/download/iframe/uniqueid/PUID-RANGE-001.mp3'
                && $request->header('Range') === ['bytes=0-9']
                && str_starts_with((string) $request->header('Authorization')[0], 'Basic ');
        });

        $downloadResponse = $this->actingAs($user)
            ->get(route('call-audits.recording', [$audit, 'download' => 1]));

        $downloadResponse->assertStatus(206)
            ->assertHeader('Content-Disposition', 'attachment; filename="llamada-PUID-RANGE-001.mp3"');
    }

    public function test_recording_reports_missing_puid_and_provider_access_errors_without_leaking_upstream_details(): void
    {
        config([
            'services.enreach_recordings.username' => 'test-recordings-user',
            'services.enreach_recordings.password' => 'test-recordings-password',
        ]);
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $missingPuidTranscription = $this->createTranscription('PUID-TEMP');
        $missingPuidTranscription->update(['call_puid' => null]);
        $missingPuidAudit = EnreachCallAudit::query()->create(['transcription_id' => $missingPuidTranscription->id, 'audit_result' => []]);

        Http::fake([
            'https://manager.masvoz.es/*' => Http::response('provider error details', 403),
        ]);

        $this->actingAs($user)
            ->get(route('call-audits.recording', $missingPuidAudit))
            ->assertNotFound()
            ->assertSee('no tiene PUID')
            ->assertDontSee('provider error details');
        Http::assertNothingSent();

        $this->actingAs($user)
            ->get(route('call-audits.recording', [$missingPuidAudit, 'diagnostic' => 1]), ['Accept' => 'application/json'])
            ->assertNotFound()
            ->assertJson(['message' => 'La grabación no está disponible porque la llamada no tiene PUID.']);

        $transcription = $this->createTranscription('PUID-FORBIDDEN-001');
        $audit = EnreachCallAudit::query()->create(['transcription_id' => $transcription->id, 'audit_result' => []]);
        $this->actingAs($user)
            ->get(route('call-audits.recording', $audit))
            ->assertStatus(502)
            ->assertSee('no ha autorizado el acceso')
            ->assertDontSee('provider error details');
    }

    public function test_real_audit_shape_is_mapped_to_compact_criteria_components(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-REAL-SHAPE');

        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'score' => null,
            'audit_result' => [
                'score' => [
                    'cobertura' => 35,
                    'estado' => 'PENDIENTE - EVIDENCIA INSUFICIENTE',
                    'alertas' => ['C06: evidencia insuficiente'],
                    'criterios' => [['id' => 'C01', 'nombre' => 'Profesionalidad', 'peso' => 9]],
                ],
                'evaluation' => [
                    'fortalezas' => 'Trato cordial.',
                    'planAccion' => 'Recordar la presentación completa.',
                    'criterios' => [[
                        'id' => 'C01',
                        'valoracion' => 'N/E',
                        'justificacion' => 'No hay atribución suficiente.',
                        'evidencia' => '[00:01] Texto literal.',
                        'evidencias' => [['texto' => '[00:01] Texto literal.', 'actor' => 'CLIENTE']],
                        'contextoEvidencias' => [['id' => 'CTX1', 'texto' => '[00:02] Contexto literal.', 'actor' => 'CLIENTE']],
                    ]],
                ],
                'sourceQuality' => ['Fuente completa.'],
                'attribution' => ['source' => 'OwnerId como contexto', 'confirmed' => false],
                'rulesVersion' => 'rules-v1',
                'evaluatorVersion' => 'eval-v1',
            ],
        ]);

        $this->actingAs($user)->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('35')
            ->assertSee('No evaluable')
            ->assertSee('Profesionalidad')
            ->assertSee('[00:01] Texto literal')
            ->assertDontSee('[Tiempo no disponible] [00:01] Texto literal')
            ->assertDontSee('Fuente completa.')
            ->assertDontSee('Contexto')
            ->assertDontSee('motivoNA')
            ->assertDontSee('evidenciaIds')
            ->assertDontSee('valoracionModelo');
    }

    public function test_13_criteria_fixture_keeps_contract_codes_names_blocks_weights_and_version(): void
    {
        $fixture = json_decode(
            file_get_contents(base_path('tests/Fixtures/call-audits/example-audit-13.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-FIXTURE-13')->id,
            'rules_version' => 'llamadas-comerciales-13-v1-20261202',
            'evaluator_version' => 'auditoria-13-criterios-v1-20261202',
            'audit_result' => $fixture,
        ]);

        $criteria = $audit->criteriaForDisplay();
        $ids = collect($criteria)->pluck('id')->all();
        $weights = collect($fixture['score']['criterios'])->sum('peso');

        $this->assertCount(13, $criteria);
        $this->assertSame(['C01', 'C03', 'C04', 'C05', 'C06', 'C07', 'C08', 'C09', 'C10', 'C11', 'C12', 'C13', 'C15'], $ids);
        $this->assertSame(100, $weights);
        $this->assertSame('Claridad, precisión y calidad de la comunicación', collect($criteria)->firstWhere('id', 'C06')['name']);
        $this->assertSame('EXCELENCIA', collect($criteria)->firstWhere('id', 'C06')['block']);

        $this->actingAs($user)->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('llamadas-comerciales-13-v1-20261202')
            ->assertSee('Claridad, precisión y calidad de la comunicación')
            ->assertDontSee('C02')
            ->assertDontSee('C14');
    }

    public function test_old_15_criteria_result_still_renders_its_original_codes_and_weights(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $ids = ['C01', 'C02', 'C03', 'C04', 'C05', 'C06', 'C07', 'C08', 'C09', 'C10', 'C11', 'C12', 'C13', 'C14', 'C15'];
        $scoreCriteria = collect($ids)->map(fn (string $id): array => [
            'id' => $id,
            'nombre' => 'Criterio antiguo ' . $id,
            'peso' => 1,
            'bloque' => 'VERSION ANTIGUA',
        ])->all();
        $evaluationCriteria = collect($ids)->map(fn (string $id): array => [
            'id' => $id,
            'valoracion' => 'Cumple',
            'justificacion' => 'Resultado antiguo.',
            'evidencias' => [],
        ])->all();
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-OLD-15')->id,
            'rules_version' => 'llamadas-comerciales-15-v4-20261127',
            'audit_result' => [
                'evaluation' => ['criterios' => $evaluationCriteria],
                'score' => ['criterios' => $scoreCriteria],
            ],
        ]);

        $criteria = $audit->criteriaForDisplay();

        $this->assertCount(15, $criteria);
        $this->assertSame('C02', $criteria[1]['id']);
        $this->assertSame('C14', $criteria[13]['id']);
        $this->assertSame(1, $criteria[1]['weight']);

        $this->actingAs($user)->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('C02')
            ->assertSee('C14');
    }

    public function test_dashboard_uses_the_new_contract_for_both_criteria_aggregates_without_mixing_versions(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $zone = Zone::query()->create(['name' => 'Zona contrato 13']);
        $dealership = Dealership::factory()->create(['zone_id' => $zone->id]);
        $commercial = User::factory()->create([
            'salesforce_user_id' => 'SF-CONTRACT-13',
            'dealership_id' => $dealership->id,
        ]);

        // El resultado antiguo se crea primero: la selección de versión debe
        // elegir el nuevo contrato por ser la auditoría más reciente.
        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CONTRACT-OLD')->id,
            'rules_version' => 'llamadas-comerciales-15-v4-20261127',
            'audit_result' => [
                'evaluation' => ['criterios' => [[
                    'id' => 'C06',
                    'nombre' => 'Nombre antiguo de C06',
                    'bloque' => 'BLOQUE ANTIGUO',
                    'valoracion' => 'No cumple',
                ]]],
            ],
        ]);

        $fixture = json_decode(
            file_get_contents(base_path('tests/Fixtures/call-audits/example-audit-13.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $fixture['attribution'] = ['employeeId' => $commercial->salesforce_user_id];

        EnreachCallAudit::query()->create([
            'transcription_id' => $this->createTranscription('PUID-CONTRACT-13')->id,
            'rules_version' => 'llamadas-comerciales-13-v1-20261202',
            'evaluator_version' => 'auditoria-13-criterios-v1-20261202',
            'audit_result' => $fixture,
        ]);

        $response = $this->actingAs($viewer)->get(route('call-audits.dashboard'));

        $response->assertOk()
            ->assertSee('llamadas-comerciales-13-v1-20261202')
            ->assertSee('Claridad, precisión y calidad de la comunicación')
            ->assertSee('Zona contrato 13')
            ->assertSee('1 auditoría excluida por versión anterior.')
            ->assertDontSee('C02')
            ->assertDontSee('C14')
            ->assertDontSee('Nombre antiguo de C06');

        foreach (['C01', 'C03', 'C04', 'C05', 'C06', 'C07', 'C08', 'C09', 'C10', 'C11', 'C12', 'C13', 'C15'] as $criterionId) {
            $response->assertSee($criterionId);
        }
    }

    public function test_not_applicable_criteria_show_only_justification(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-NA');

        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'audit_result' => [
                'evaluation' => [
                    'criterios' => [
                        [
                            'id' => 'C10',
                            'valoracion' => 'N/A',
                            'justificacion' => 'C10 no aplica a esta llamada.',
                            'evidencias' => [['texto' => 'Evidencia C10 que no debe mostrarse.']],
                            'contextoEvidencias' => [['texto' => 'Contexto C10 que no debe mostrarse.']],
                        ],
                        [
                            'id' => 'C11',
                            'valoracion' => 'N/E',
                            'justificacion' => 'C11 no es evaluable.',
                            'evidencias' => [['texto' => 'Evidencia C11 visible.']],
                        ],
                    ],
                ],
            ],
        ]);

        $this->actingAs($user)->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('No aplicable')
            ->assertSee('C10 no aplica a esta llamada.')
            ->assertDontSee('Evidencia C10 que no debe mostrarse.')
            ->assertDontSee('Contexto C10 que no debe mostrarse.')
            ->assertSee('Evidencia C11 visible.');
    }

    public function test_detail_formats_evidence_times_for_criteria_and_alerts_without_repeating_timestamps(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-TIMES');
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'audit_result' => [
                'requiresListening' => true,
                'alerts' => [[
                    'codigo' => 'MP01',
                    'motivo' => 'Aviso con tiempo estructurado.',
                    'evidencias' => [['texto' => 'Cita de alerta', 'desde' => 364]],
                ]],
                'evaluation' => [
                    'criterios' => [[
                        'id' => 'C01',
                        'valoracion' => 'Cumple',
                        'justificacion' => 'Justificación.',
                        'evidencias' => [
                            ['texto' => 'Cita de criterio', 'desde' => 247],
                            ['texto' => 'Cita sin tiempo'],
                            ['texto' => '[00:06:04] Cita ya marcada'],
                        ],
                    ]],
                ],
            ],
        ]);

        $this->actingAs($user)->get(route('call-audits.show', $audit))
            ->assertOk()
            ->assertSee('[00:04:07] Cita de criterio')
            ->assertSee('[Tiempo no disponible] Cita sin tiempo')
            ->assertSee('[00:06:04] Cita ya marcada')
            ->assertSee('[00:06:04] Cita de alerta')
            ->assertDontSee('[00:06:04] [00:06:04] Cita ya marcada')
            ->assertDontSee('247')
            ->assertDontSee('364');
    }

    public function test_dashboard_calculates_criterion_compliance_without_using_global_score_or_na_ne_in_denominator(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        foreach ([
            ['status' => 'Cumple', 'score' => 8],
            ['status' => 'Cumple', 'score' => null],
            ['status' => 'Cumple parcialmente', 'score' => null],
            ['status' => 'No cumple', 'score' => null],
            ['status' => 'N/A', 'score' => null],
            ['status' => 'N/E', 'score' => null],
        ] as $index => $item) {
            $transcription = $this->createTranscription('PUID-COMPLIANCE-' . $index);
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'score' => $item['score'],
                'rules_version' => 'rules-current',
                'audit_result' => [
                    'evaluation' => [
                        'criterios' => [[
                            'id' => 'C03',
                            'nombre' => 'Cierre',
                            'bloque' => 'Proceso comercial',
                            'valoracion' => $item['status'],
                        ]],
                    ],
                ],
            ]);
        }

        $this->actingAs($user)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('Cumplimiento por criterio')
            ->assertSee('Versión de reglas:')
            ->assertSee('rules-current')
            ->assertSee('C03 · Cierre')
            ->assertSee('62,5%')
            ->assertSee('Evaluables: 4')
            ->assertSee('Evaluables: 4 · Cumple: 2 · Parcial: 1 · No cumple: 1 · N/A: 1 · N/E: 1');
    }

    public function test_dashboard_keeps_real_zero_compliance_and_excludes_an_older_rules_version(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        $oldTranscription = $this->createTranscription('PUID-COMPLIANCE-OLD');
        EnreachCallAudit::query()->create([
            'transcription_id' => $oldTranscription->id,
            'rules_version' => 'rules-old',
            'audit_result' => [
                'evaluation' => ['criterios' => [['id' => 'C11', 'nombre' => 'Garantía', 'valoracion' => 'Cumple']]],
            ],
        ]);

        foreach (['No cumple', 'No cumple'] as $index => $status) {
            $transcription = $this->createTranscription('PUID-COMPLIANCE-ZERO-' . $index);
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'rules_version' => 'rules-current',
                'audit_result' => [
                    'evaluation' => ['criterios' => [['id' => 'C11', 'nombre' => 'Garantía', 'valoracion' => $status]]],
                ],
            ]);
        }

        $this->actingAs($user)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('C11 · Garantía')
            ->assertSee('0,0%')
            ->assertSee('Evaluables: 2')
            ->assertSee('1 auditoría excluida por versión anterior.');
    }

    public function test_dashboard_matrix_uses_national_and_resolved_zone_counts_without_averaging_percentages(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);
        $north = Zone::query()->create(['name' => 'Zona Matriz Norte']);
        $south = Zone::query()->create(['name' => 'Zona Matriz Sur']);
        $northDealership = Dealership::factory()->create(['zone_id' => $north->id]);
        $southDealership = Dealership::factory()->create(['zone_id' => $south->id]);
        $northCommercial = User::factory()->create(['salesforce_user_id' => 'SF-MATRIX-NORTH', 'dealership_id' => $northDealership->id]);
        $southCommercial = User::factory()->create(['salesforce_user_id' => 'SF-MATRIX-SOUTH', 'dealership_id' => $southDealership->id]);

        foreach ([
            ['puid' => 'PUID-MATRIX-NORTH', 'employeeId' => $northCommercial->salesforce_user_id, 'status' => 'Cumple'],
            ['puid' => 'PUID-MATRIX-SOUTH', 'employeeId' => $southCommercial->salesforce_user_id, 'status' => 'No cumple'],
            ['puid' => 'PUID-MATRIX-UNRESOLVED', 'employeeId' => 'SF-MATRIX-UNKNOWN', 'status' => 'Cumple parcialmente'],
        ] as $item) {
            $transcription = $this->createTranscription($item['puid']);
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'rules_version' => 'rules-matrix',
                'audit_result' => [
                    'attribution' => ['employeeId' => $item['employeeId']],
                    'evaluation' => ['criterios' => [[
                        'id' => 'C03',
                        'nombre' => 'Criterio matriz',
                        'bloque' => 'Bloque matriz',
                        'valoracion' => $item['status'],
                    ]]],
                ],
            ]);
        }

        $this->actingAs($viewer)->get(route('call-audits.dashboard'))
            ->assertOk()
            ->assertSee('Matriz de cumplimiento por zona')
            ->assertSee('Zona Matriz Norte')
            ->assertSee('Zona Matriz Sur')
            ->assertSee('C03 · Criterio matriz')
            ->assertSee('50,0%')
            ->assertSee('100,0%')
            ->assertSee('0,0%');
    }

    public function test_list_sorting_is_server_side_numeric_and_keeps_nulls_last(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        foreach ([
            ['puid' => 'PUID-ZERO', 'score' => 0, 'coverage' => 2],
            ['puid' => 'PUID-NULL', 'score' => null, 'coverage' => null],
            ['puid' => 'PUID-EIGHT', 'score' => 8, 'coverage' => 10],
        ] as $index => $item) {
            $transcription = $this->createTranscription($item['puid']);
            $audit = EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'score' => $item['score'],
                'audit_result' => ['score' => ['cobertura' => $item['coverage']]],
            ]);
            $audit->forceFill(['created_at' => now()->addSeconds($index)])->save();
        }

        $this->actingAs($user)
            ->get(route('call-audits.index', ['sort' => 'score', 'direction' => 'asc']))
            ->assertOk()
            ->assertSeeInOrder(['PUID-ZERO', 'PUID-EIGHT', 'PUID-NULL'])
            ->assertSee('aria-sort="ascending"', false);

        $this->get(route('call-audits.index', ['sort' => 'score', 'direction' => 'desc']))
            ->assertOk()
            ->assertSeeInOrder(['PUID-EIGHT', 'PUID-ZERO', 'PUID-NULL'])
            ->assertSee('aria-sort="descending"', false);

        $this->get(route('call-audits.index', ['sort' => 'coverage', 'direction' => 'asc']))
            ->assertOk()
            ->assertSeeInOrder(['PUID-ZERO', 'PUID-EIGHT', 'PUID-NULL']);

        $descending = $this->get(route('call-audits.index', ['sort' => 'score', 'direction' => 'desc']))
            ->assertOk();
        $this->assertStringContainsString(
            'href="' . route('call-audits.index') . '"',
            $descending->getContent(),
        );

        $this->get(route('call-audits.index'))
            ->assertOk()
            ->assertSeeInOrder(['PUID-EIGHT', 'PUID-NULL', 'PUID-ZERO']);
    }

    public function test_list_filters_by_commercial_date_and_score_status(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $commercial = User::factory()->create([
            'name' => 'Comercial Filtrado',
            'salesforce_user_id' => 'SF-FILTERED-001',
        ]);
        $otherCommercial = User::factory()->create([
            'name' => 'Otro Comercial',
            'salesforce_user_id' => 'SF-FILTERED-002',
        ]);
        $commercialWithoutTranscription = User::factory()->create([
            'name' => 'Comercial Sin Llamadas',
            'salesforce_user_id' => 'SF-FILTERED-003',
        ]);
        $this->grant($user);

        $matchingTranscription = $this->createTranscription('PUID-FILTER-MATCH');
        $matchingAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $matchingTranscription->id,
            'score' => 7,
            'audit_result' => ['attribution' => ['employeeId' => $commercial->salesforce_user_id]],
        ]);
        $matchingAudit->forceFill(['created_at' => '2026-04-15 12:00:00'])->save();

        $otherTranscription = $this->createTranscription('PUID-FILTER-OTHER');
        $otherAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $otherTranscription->id,
            'score' => 8,
            'audit_result' => ['attribution' => ['employeeId' => $otherCommercial->salesforce_user_id]],
        ]);
        $otherAudit->forceFill(['created_at' => '2026-04-15 12:00:00'])->save();

        $this->actingAs($user)->get(route('call-audits.index', [
            'commercial' => $commercial->salesforce_user_id,
            'date_from' => '2026-04-01',
            'date_to' => '2026-04-30',
            'puid' => 'MATCH',
            'score_filter' => 'passed',
        ]))
            ->assertOk()
            ->assertSee('PUID-FILTER-MATCH')
            ->assertDontSee('PUID-FILTER-OTHER')
            ->assertSee('Comercial Filtrado')
            ->assertDontSee('Comercial Sin Llamadas');
    }

    public function test_zone_filter_uses_current_dealership_membership_and_limits_commercial_options(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($viewer);

        $north = Zone::query()->create(['name' => 'Zona Norte']);
        $south = Zone::query()->create(['name' => 'Zona Sur']);
        $northDealership = Dealership::factory()->create(['zone_id' => $north->id]);
        $southDealership = Dealership::factory()->create(['zone_id' => $south->id]);
        $northCommercial = User::factory()->create([
            'name' => 'Comercial Norte',
            'salesforce_user_id' => 'SF-ZONE-NORTH',
            'dealership_id' => $northDealership->id,
        ]);
        $southCommercial = User::factory()->create([
            'name' => 'Comercial Sur',
            'salesforce_user_id' => 'SF-ZONE-SOUTH',
            'dealership_id' => $southDealership->id,
        ]);

        $northTranscription = $this->createTranscription('PUID-ZONE-NORTH');
        EnreachCallAudit::query()->create([
            'transcription_id' => $northTranscription->id,
            'score' => 8,
            'audit_result' => ['attribution' => ['employeeId' => $northCommercial->salesforce_user_id]],
        ]);
        $southTranscription = $this->createTranscription('PUID-ZONE-SOUTH');
        EnreachCallAudit::query()->create([
            'transcription_id' => $southTranscription->id,
            'score' => 8,
            'audit_result' => ['attribution' => ['employeeId' => $southCommercial->salesforce_user_id]],
        ]);
        $unidentifiedTranscription = $this->createTranscription('PUID-ZONE-UNIDENTIFIED');
        EnreachCallAudit::query()->create([
            'transcription_id' => $unidentifiedTranscription->id,
            'score' => 8,
            'audit_result' => [],
        ]);

        $this->actingAs($viewer)->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('PUID-ZONE-UNIDENTIFIED')
            ->assertSee('Comercial Norte')
            ->assertSee('Comercial Sur');

        $this->get(route('call-audits.index', [
            'zone_id' => $north->id,
            'commercial' => $southCommercial->salesforce_user_id,
        ]))
            ->assertOk()
            ->assertSee('PUID-ZONE-NORTH')
            ->assertDontSee('PUID-ZONE-SOUTH')
            ->assertDontSee('PUID-ZONE-UNIDENTIFIED')
            ->assertDontSee('Comercial Sur');

        $emptyZone = Zone::query()->create(['name' => 'Zona Sin Usuarios']);
        $this->get(route('call-audits.index', ['zone_id' => $emptyZone->id]))
            ->assertOk()
            ->assertSee('No hay auditorías IA disponibles.');
    }

    public function test_score_pills_use_red_for_failed_yellow_for_mid_range_and_blue_for_high_scores(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        foreach ([['puid' => 'PUID-FAILED', 'score' => 4], ['puid' => 'PUID-MID', 'score' => 7.5], ['puid' => 'PUID-HIGH', 'score' => 8]] as $item) {
            $transcription = $this->createTranscription($item['puid']);
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'score' => $item['score'],
                'audit_result' => [],
            ]);
        }

        $this->actingAs($user)->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('bg-red-100 text-red-800', false)
            ->assertSee('bg-yellow-100 text-yellow-800', false)
            ->assertSee('bg-blue-100 text-blue-800', false);
    }

    public function test_audit_filters_can_return_results_without_rendering_a_full_page(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-AJAX');
        EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'score' => 8,
            'audit_result' => [],
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('call-audits.index', ['puid' => 'AJAX', 'ajax' => 1]))
            ->assertOk()
            ->assertJsonStructure(['html', 'total'])
            ->assertJsonPath('total', 1);

        $this->assertStringContainsString('PUID-AJAX', (string) $response->json('html'));
    }

    public function test_call_type_filter_uses_transcription_motivo_and_is_preserved_in_dashboard_links(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        foreach ([['puid' => 'PUID-TYPE-OTHER', 'motivo' => 'Otro'], ['puid' => 'PUID-TYPE-UNCLASSIFIED', 'motivo' => null]] as $item) {
            $transcription = $this->createTranscription($item['puid']);
            $transcription->forceFill([
                'transcript_raw' => ['_hrmotor_classification' => ['motivo' => $item['motivo']]],
            ])->save();
            EnreachCallAudit::query()->create([
                'transcription_id' => $transcription->id,
                'audit_result' => [],
            ]);
        }

        $listResponse = $this->actingAs($user)
            ->get(route('call-audits.index', ['call_type' => 'Otro']))
            ->assertOk()
            ->assertSee('option value="Otro" selected', false)
            ->assertSee('PUID-TYPE-OTHER')
            ->assertDontSee('PUID-TYPE-UNCLASSIFIED')
            ->assertSee('call_type=Otro', false);
        foreach (['Venta', 'Venta con cambio', 'Tasación', 'Financiación', 'Garantía', 'Postventa', 'Seguimiento', 'Otro', 'Sin clasificar'] as $callType) {
            $this->assertStringContainsString('value="' . $callType . '"', (string) $listResponse->getContent());
        }

        $ajaxResponse = $this->getJson(route('call-audits.index', ['call_type' => 'Sin clasificar', 'ajax' => 1]))
            ->assertOk()
            ->assertJsonPath('total', 1);
        $this->assertStringContainsString('PUID-TYPE-UNCLASSIFIED', (string) $ajaxResponse->json('html'));

        $dashboardResponse = $this->get(route('call-audits.dashboard', [
            'date_from' => now()->subDay()->toDateString(),
            'date_to' => now()->toDateString(),
        ]))
            ->assertOk()
            ;
        $this->assertLinkHasQuery($dashboardResponse, route('call-audits.index', [
            'date_from' => now()->subDay()->toDateString(),
            'date_to' => now()->toDateString(),
            'user_type' => 'commercials',
            'call_type' => 'Otro',
        ]), [
            'date_from' => now()->subDay()->toDateString(),
            'date_to' => now()->toDateString(),
            'user_type' => 'commercials',
            'call_type' => 'Otro',
        ]);
    }

    public function test_list_highlights_listening_required_without_inferencing_it_from_score(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);

        $rootTrue = $this->createTranscription('PUID-LISTEN-NULL');
        $rootTrueAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $rootTrue->id,
            'score' => null,
            'audit_result' => [
                'requiresListening' => true,
                'alerts' => [[
                    'codigo' => 'C10-CRIT',
                    'criterio' => 'C10',
                    'severidad' => 'alta',
                    'motivo' => 'Contrastar la atribución con el audio.',
                    'evidencias' => [['texto' => 'Cita literal', 'desde' => '00:12', 'hasta' => '00:15']],
                ]],
                'score' => [
                    'requiereEscucha' => false,
                    'avisos' => [[
                        'codigo' => 'C10-CRIT',
                        'criterio' => 'C10',
                        'severidad' => 'alta',
                        'motivo' => 'Contrastar la atribución con el audio.',
                        'evidencias' => [['texto' => 'Cita literal', 'desde' => '00:12', 'hasta' => '00:15']],
                    ]],
                ],
            ],
        ]);

        $rootFalse = $this->createTranscription('PUID-LISTEN-FALSE');
        $rootFalseAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $rootFalse->id,
            'score' => 0,
            'audit_result' => ['requiresListening' => 'false', 'score' => ['requiereEscucha' => true]],
        ]);

        $fallback = $this->createTranscription('PUID-LISTEN-FALLBACK');
        $fallbackAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $fallback->id,
            'score' => 0,
            'audit_result' => ['score' => ['requiereEscucha' => true]],
        ]);

        $missing = $this->createTranscription('PUID-LISTEN-MISSING');
        $missingAudit = EnreachCallAudit::query()->create([
            'transcription_id' => $missing->id,
            'score' => 0,
            'audit_result' => [],
        ]);

        $this->assertTrue($rootTrueAudit->requiresListening());
        $this->assertCount(1, $rootTrueAudit->listeningAlerts());
        $this->assertFalse($rootFalseAudit->requiresListening());
        $this->assertTrue($fallbackAudit->requiresListening());
        $this->assertFalse($missingAudit->requiresListening());

        $this->actingAs($user)->get(route('call-audits.index'))
            ->assertOk()
            ->assertSee('PUID-LISTEN-NULL')
            ->assertSee('PUID-LISTEN-FALLBACK')
            ->assertSee('Requiere escucha')
            ->assertSee('bg-red-50/80', false);

        $this->get(route('call-audits.show', $rootTrueAudit))
            ->assertOk()
            ->assertSee('Requiere escucha del responsable')
            ->assertSee('C10-CRIT')
            ->assertSee('Cita literal')
            ->assertSee('00:12')
            ->assertSee('Sin nota');

        $this->get(route('call-audits.show', $rootFalseAudit))
            ->assertOk()
            ->assertDontSee('Requiere escucha del responsable');

        $this->get(route('call-audits.index', ['requires_listening' => 1]))
            ->assertOk()
            ->assertSee('PUID-LISTEN-NULL')
            ->assertSee('PUID-LISTEN-FALLBACK')
            ->assertDontSee('PUID-LISTEN-FALSE')
            ->assertDontSee('PUID-LISTEN-MISSING');
    }

    public function test_detail_hides_only_alerts_already_shown_in_listening_block(): void
    {
        $audit = new EnreachCallAudit;
        $audit->audit_result = [
            'alerts' => [[
                'codigo' => 'C10',
                'criterio' => 'C10',
                'motivo' => 'Contrastar la frase con el audio.',
                'evidencias' => [['texto' => 'Cita repetida', 'desde' => '00:10']],
            ]],
            'score' => [
                'avisos' => [[
                    'codigo' => 'C10',
                    'criterio' => 'C10',
                    'motivo' => 'Contrastar la frase con el audio.',
                    'evidencias' => [['texto' => 'Cita repetida', 'desde' => '00:10']],
                ], [
                    'codigo' => 'C10',
                    'criterio' => 'C10',
                    'motivo' => 'Hecho distinto con el mismo código.',
                    'evidencias' => [['texto' => 'Otra cita', 'desde' => '00:20']],
                ]],
            ],
        ];

        $this->assertCount(2, $audit->listeningAlerts());
        $this->assertCount(0, $audit->additionalAlerts());

        $auditResult = $audit->auditResultData();
        $auditResult['score']['alertas'] = [
            'Contrastar la frase con el audio.',
            'Aviso adicional distinto.',
        ];
        $audit->audit_result = $auditResult;

        $additional = $audit->additionalAlerts();

        $this->assertCount(1, $additional);
        $this->assertSame('Aviso adicional distinto.', $additional[0]['reason']);
    }

    public function test_detail_hides_legacy_critical_text_when_it_matches_structured_incident(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGER, 'extra_role' => null]);
        $this->grant($user);
        $transcription = $this->createTranscription('PUID-MP01-DUPLICATE');
        $audit = EnreachCallAudit::query()->create([
            'transcription_id' => $transcription->id,
            'audit_result' => [
                'requiresListening' => true,
                'alerts' => [[
                    'codigo' => 'MP01',
                    'criterio' => 'C03',
                    'motivo' => "El comercial utiliza una expresión ofensiva ('cabrón') hacia el cliente.",
                    'evidencias' => [['texto' => "No me llame así, cabrón.", 'desde' => '00:42']],
                ]],
                'score' => [
                    'alertas' => ["CRÍTICO: MP01 El comercial utiliza una expresión ofensiva ('cabrón') hacia el cliente."],
                ],
            ],
        ]);

        $html = (string) $this->actingAs($user)->get(route('call-audits.show', $audit))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, e("El comercial utiliza una expresión ofensiva ('cabrón') hacia el cliente.")));
        $this->assertStringContainsString('Código: MP01', $html);
        $this->assertStringNotContainsString('Alertas relevantes', $html);
    }

    public function test_structured_evidence_replaces_combined_text_and_deduplicates_per_criterion(): void
    {
        $audit = new EnreachCallAudit;
        $audit->audit_result = [
            'score' => [
                'criterios' => [
                    ['id' => 'C03', 'nombre' => 'Criterio tres', 'peso' => 1],
                    ['id' => 'C04', 'nombre' => 'Criterio cuatro', 'peso' => 1],
                ],
            ],
            'evaluation' => [
                'criterios' => [
                    [
                        'id' => 'C03',
                        'valoracion' => 'Cumple',
                        'evidencia' => 'BLOQUE COMBINADO QUE NO DEBE MOSTRARSE',
                        'evidencias' => [
                            ['id' => 'F03', 'texto' => 'Cita C03 uno', 'actor' => 'CLIENTE', 'desde' => '00:01'],
                            ['id' => 'F03', 'texto' => 'Duplicada por id', 'actor' => 'CLIENTE', 'desde' => '00:01'],
                            ['texto' => 'Cita C03 dos', 'actor' => 'CLIENTE', 'desde' => '00:02'],
                            ['texto' => 'Cita C03 dos', 'actor' => 'CLIENTE', 'desde' => '00:03'],
                        ],
                        'contextoEvidencias' => [
                            ['texto' => 'Contexto C03'],
                            ['texto' => '  CITA   C03 UNO ', 'actor' => 'CLIENTE', 'desde' => '00:01'],
                        ],
                    ],
                    [
                        'id' => 'C04',
                        'valoracion' => 'Cumple',
                        'evidencia' => 'OTRO BLOQUE COMBINADO',
                        'evidencias' => [
                            ['id' => 'F04', 'texto' => 'Cita C04 uno', 'actor' => 'COMERCIAL', 'desde' => '00:04'],
                            ['id' => 'F05', 'texto' => 'Cita C04 dos', 'actor' => 'CLIENTE', 'desde' => '00:05'],
                        ],
                    ],
                ],
            ],
        ];

        $criteria = collect($audit->criteriaForDisplay())->keyBy('id');

        $this->assertCount(3, $criteria['C03']['evidence']);
        $this->assertSame(['Cita C03 uno', 'Cita C03 dos', 'Cita C03 dos'], collect($criteria['C03']['evidence'])->pluck('text')->all());
        $this->assertSame(['Contexto C03'], collect($criteria['C03']['context'])->pluck('text')->all());
        $this->assertCount(2, $criteria['C04']['evidence']);
        $this->assertNotContains('BLOQUE COMBINADO QUE NO DEBE MOSTRARSE', collect($criteria['C03']['evidence'])->pluck('text')->all());
        $this->assertNotContains('OTRO BLOQUE COMBINADO', collect($criteria['C04']['evidence'])->pluck('text')->all());
    }

    private function createTranscription(string $puid, bool $audited = true): EnreachCallTranscription
    {
        return EnreachCallTranscription::query()->create([
            'salesforce_task_id' => 'TASK-' . $puid,
            'call_puid' => $puid,
            'transcript_text' => 'Contenido no confiable',
            'audited_by_ai' => $audited,
        ]);
    }

    private function assertLinkHasQuery(TestResponse $response, string $expectedUrl, array $expectedQuery): void
    {
        $expectedPath = parse_url($expectedUrl, PHP_URL_PATH);
        preg_match_all('/href="([^"]+)"/', (string) $response->getContent(), $matches);

        foreach ($matches[1] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (parse_url($href, PHP_URL_PATH) !== $expectedPath) {
                continue;
            }

            parse_str((string) parse_url($href, PHP_URL_QUERY), $actualQuery);
            $matchesQuery = true;

            foreach ($expectedQuery as $key => $value) {
                if ((string) ($actualQuery[$key] ?? '') !== (string) $value) {
                    $matchesQuery = false;
                    break;
                }
            }

            if ($matchesQuery) {
                return;
            }
        }

        $this->fail('No se encontró un enlace a ' . $expectedPath . ' con los parámetros esperados: ' . json_encode($expectedQuery, JSON_UNESCAPED_UNICODE));
    }

    private function grant(User $user, string $permission = 'call-audits.view'): void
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
