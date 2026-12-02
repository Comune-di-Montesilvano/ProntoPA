<?php

namespace Tests\Feature;

use App\Models\Impresa;
use App\Models\User;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ogni ruolo trova nel menu laterale le sue pagine (operai e ditte lo avevano vuoto). */
class SidebarRuoliTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
    }

    /** @return list<string> href dei link del menu laterale */
    private function menu(User $u, string $pagina): array
    {
        $html = $this->actingAs($u)->get($pagina)->assertOk()->getContent();
        $aside = substr($html, strpos($html, '<aside'), strpos($html, '</aside>') - strpos($html, '<aside'));
        preg_match_all('/<a href="([^"]+)"\s+class="pa-sb-link/', $aside, $m);

        return $m[1];
    }

    public function test_operaio(): void
    {
        $u = User::factory()->create();
        $u->assignRole('operaio');

        $menu = $this->menu($u, route('operaio.dashboard'));

        $this->assertContains(route('operaio.dashboard'), $menu);
        $this->assertContains(route('operaio.mappa'), $menu);
        $this->assertContains(route('operaio.statistiche'), $menu);
    }

    public function test_ditta(): void
    {
        $impresa = Impresa::create(['ragione_sociale' => 'Edil', 'attiva' => true]);
        $u = User::factory()->create(['auth_source' => 'spid', 'id_impresa' => $impresa->id_impresa, 'email_verified_at' => now()]);
        $u->assignRole('impresa');

        $menu = $this->menu($u, route('imprese.dashboard'));

        $this->assertContains(route('imprese.dashboard'), $menu);
        $this->assertContains(route('imprese.reports.riepilogo'), $menu);
    }
}
