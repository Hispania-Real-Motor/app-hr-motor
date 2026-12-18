<?php

namespace Tests\Feature;

use App\Models\Dealership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgendaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_users_in_agenda_show_extra_role_and_dealership_below_the_name(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'extra_role' => null,
        ]);

        $dealership = Dealership::factory()->create([
            'name' => 'Bilbao',
        ]);

        User::factory()->create([
            'name' => 'Laura Comercial',
            'role' => User::ROLE_USER,
            'extra_role' => User::ROLE_COMMERCIAL,
            'dealership' => 'Bilbao',
            'dealership_id' => $dealership->id,
        ]);

        $response = $this->actingAs($admin)->get(route('agenda.index'));

        $response
            ->assertOk()
            ->assertSee('Laura Comercial')
            ->assertSee('Comercial · Bilbao', false)
            ->assertSee('Teléfono')
            ->assertSee('Extensión Enreach')
            ->assertDontSee('Telefono')
            ->assertDontSee('Extension Enreach');
    }

    public function test_agenda_uses_only_the_primary_dealership_for_a_multi_dealership_user(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $principal = Dealership::factory()->create(['name' => 'Agenda Principal']);
        $secondaryOne = Dealership::factory()->create(['name' => 'Agenda Secundaria Uno']);
        $secondaryTwo = Dealership::factory()->create(['name' => 'Agenda Secundaria Dos']);
        $user = User::factory()->create([
            'name' => 'Usuario Agenda Principal',
            'dealership' => $principal->name,
            'dealership_id' => $principal->id,
        ]);
        $user->secondaryDealerships()->sync([$secondaryOne->id, $secondaryTwo->id]);

        $response = $this->actingAs($admin)->get(route('agenda.index'));

        $response
            ->assertOk()
            ->assertSee('Usuario Agenda Principal')
            ->assertSee('Comercial · ' . $principal->name, false)
            ->assertDontSee($secondaryOne->name)
            ->assertDontSee($secondaryTwo->name);
    }
}
