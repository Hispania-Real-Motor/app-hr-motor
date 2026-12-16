<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyOrganigramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_authenticated_user_sees_the_pending_organigram_until_the_pdf_is_uploaded(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_USER]);
        config(['services.company.organigram_pdf_path' => 'tests/Fixtures/company/missing-organigram.pdf']);

        $this->actingAs($user)
            ->get(route('empresa.index'))
            ->assertOk()
            ->assertSee('class="relative -mb-16 overflow-hidden bg-slate-50"', false)
            ->assertSee('class="relative mx-auto -mt-6 max-w-7xl px-6 pb-7 lg:px-8"', false)
            ->assertSee('class="h-[28rem] w-full"', false)
            ->assertSee('Organigrama', false)
            ->assertSee('Ver el organigrama', false)
            ->assertSee('src="https://www.youtube-nocookie.com/embed/4RRHDOQZDXQ"', false)
            ->assertSee('loading="lazy"', false)
            ->assertDontSee('organigrama-video-button', false)
            ->assertDontSee('data-src=', false)
            ->assertSee('El organigrama se mostrará aquí cuando se suba el PDF.', false)
            ->assertDontSee('Abrir PDF', false)
            ->assertDontSee('Descargar PDF', false)
            ->assertDontSee('href="'.route('empresa.organigrama.pdf').'"', false);
    }

    public function test_authenticated_user_can_view_and_download_the_private_organigram_pdf(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_USER]);
        config(['services.company.organigram_pdf_path' => 'tests/Fixtures/company/Organigrama_HR_Motor.pdf']);

        $this->actingAs($user)
            ->get(route('empresa.index'))
            ->assertOk()
            ->assertSee('src="'.route('empresa.organigrama.pdf').'#page=1&view=FitH"', false)
            ->assertSee('max-h-[680px]', false)
            ->assertSee('ábrelo en otra pestaña', false)
            ->assertDontSee('Abrir PDF', false)
            ->assertDontSee('Descargar PDF', false);

        $this->actingAs($user)
            ->get(route('empresa.organigrama.pdf'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($user)
            ->get(route('empresa.organigrama.pdf', ['download' => 1]))
            ->assertDownload('Organigrama_HR_Motor.pdf');
    }

    public function test_organigram_pdf_requires_authentication(): void
    {
        $this->get(route('empresa.organigrama.pdf'))->assertRedirect();
    }
}
