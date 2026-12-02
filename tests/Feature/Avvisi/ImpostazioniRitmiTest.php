<?php

namespace Tests\Feature\Avvisi;

use App\Models\AvvisoInAttesa;
use App\Models\Impostazione;
use App\Models\User;
use App\Support\Avvisi\Categorie;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 1.0.23: ritmi configurabili solo per nuove, esiti, scadenze, inattività; il resto parte subito. */
class ImpostazioniRitmiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, RolesAndPermissionsSeeder::class, ImpostazioniSeeder::class]);
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, \Illuminate\Routing\Middleware\ThrottleRequests::class]);
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->assignRole('admin');

        return $u;
    }

    public function test_seeder_crea_ritmi_di_default(): void
    {
        $this->assertSame('subito', Categorie::ritmo('assegnazioni'));
        $this->assertSame('due_ore', Impostazione::find('avvisi_ritmo_nuove')?->valore);
        $this->assertSame('due_volte', Impostazione::find('avvisi_ritmo_scadenze')?->valore);
        $this->assertSame('14:00', Impostazione::get('avvisi_ora_pomeriggio'));
        $this->assertNull(Impostazione::find('avvisi_ritmo_lavoro'));
        $this->assertTrue((bool) Impostazione::get('telegram_riepiloghi'));
    }

    public function test_seeder_idempotente_non_sovrascrive(): void
    {
        Impostazione::set('avvisi_ritmo_nuove', 'due_volte');

        $this->seed(ImpostazioniSeeder::class);
        $this->seed(ImpostazioniSeeder::class);

        $this->assertSame('due_volte', Categorie::ritmo('nuove'));
    }

    public function test_admin_salva_ritmo_e_rifiuta_ora(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->patch(route('admin.regole.avvisi.update'), [
            'impostazioni' => ['avvisi_ritmo_esiti' => 'giorno', 'avvisi_ora_pomeriggio' => '13:30'],
        ])->assertSessionHasNoErrors();
        $this->assertSame('giorno', Categorie::ritmo('esiti'));
        $this->assertSame('13:30', Impostazione::get('avvisi_ora_pomeriggio'));

        foreach (['ora', 'subito'] as $vietato) {
            $this->actingAs($admin)->patch(route('admin.regole.avvisi.update'), [
                'impostazioni' => ['avvisi_ritmo_nuove' => $vietato],
            ])->assertSessionHasErrors('impostazioni.avvisi_ritmo_nuove');
        }
    }

    public function test_ordine_ed_etichette_complete(): void
    {
        $this->assertSame(['nuove', 'esiti', 'scadenze', 'inattivita'], Categorie::CONFIGURABILI);
        foreach (Categorie::ORDINE as $categoria) {
            $this->assertNotSame('', Categorie::etichetta($categoria));
        }
        foreach (Categorie::CONFIGURABILI as $categoria) {
            $this->assertArrayHasKey($categoria, Categorie::DEFAULT);
        }
    }

    public function test_pagina_avvisi_mostra_solo_le_configurabili(): void
    {
        $this->actingAs($this->admin())->get(route('admin.regole.avvisi'))
            ->assertOk()
            ->assertSee('Ogni 2 ore')
            ->assertSee('Due volte al giorno')
            ->assertSee('Una volta al giorno')
            ->assertSee('avvisi_ora_pomeriggio', false)
            ->assertSee('partono subito')
            ->assertDontSee('avvisi_ritmo_lavoro', false)
            ->assertDontSee('Ogni ora');
    }

    public function test_migration_porta_i_default_e_toglie_le_immediate(): void
    {
        DB::table('impostazioni')->where('chiave', 'like', 'avvisi_ritmo_%')->delete();
        foreach (['assegnazioni' => 'ora', 'lavoro' => 'ora', 'nuove' => 'giorno', 'esiti' => 'giorno', 'scadenze' => 'ora', 'inattivita' => 'giorno'] as $c => $v) {
            DB::table('impostazioni')->insert(['chiave' => "avvisi_ritmo_$c", 'valore' => $v, 'tipo' => 'text', 'gruppo' => 'avvisi']);
        }
        AvvisoInAttesa::create([
            'id_notifica' => 'x', 'destinatario_tipo' => 'utente', 'id_utente' => 1, 'email' => '',
            'categoria' => 'nuove', 'ritmo' => 'ora', 'id_segnalazione' => 1, 'tipo' => 'NuovaSegnalazioneNotification',
            'notifica' => 'x', 'tentativi' => 0,
        ]);

        (require database_path('migrations/2026_12_02_000001_avvisi_ritmi_subito.php'))->up();

        $valori = DB::table('impostazioni')->where('chiave', 'like', 'avvisi_ritmo_%')->pluck('valore', 'chiave')->all();
        $this->assertEqualsCanonicalizing([
            'avvisi_ritmo_nuove' => 'due_ore', 'avvisi_ritmo_esiti' => 'due_volte',
            'avvisi_ritmo_scadenze' => 'due_volte', 'avvisi_ritmo_inattivita' => 'due_volte',
        ], $valori);
        $this->assertSame('due_ore', AvvisoInAttesa::sole()->ritmo);
    }
}
