<?php

namespace Tests\Feature\Segnalazioni;

use App\Models\Appalto;
use App\Models\Impresa;
use App\Models\NotaSegnalazione;
use App\Models\Segnalazione;
use App\Models\User;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** 1.0.23: il comune sceglie a chi scrive col pulsante, non con un selettore da ricordare. */
class CompositoreDestinazioneTest extends TestCase
{
    use RefreshDatabase;

    private User $gestore;

    private User $segnalatore;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        Notification::fake();
        $this->gestore = User::factory()->create(['supervisore_segnalazioni' => true]);
        $this->gestore->assignRole('gestore');
        $this->segnalatore = User::factory()->create(['auth_source' => 'ldap']);
        $this->segnalatore->assignRole('segnalatore');
        $impresa = Impresa::create(['ragione_sociale' => 'Edil Adriatica']);
        $appalto = Appalto::create(['descrizione' => 'Edile', 'id_impresa' => $impresa->id_impresa, 'valido' => true]);
        $this->s = Segnalazione::factory()->create([
            'id_utente_segnalazione' => $this->segnalatore->id, 'id_stato_segnalazione' => 4, 'id_appalto' => $appalto->id_appalto,
        ]);
    }

    private function nota(User $chi, array $dati): NotaSegnalazione
    {
        $this->actingAs($chi)->post(route('segnalazioni.nota', $this->s), $dati + ['testo' => 'Potete ricontrollare?'])->assertRedirect();

        return NotaSegnalazione::latest('id_nota')->firstOrFail();
    }

    public function test_nota_interna(): void
    {
        $n = $this->nota($this->gestore, ['destinazione' => 'comune']);

        $this->assertFalse((bool) $n->visibile_web);
        $this->assertFalse((bool) $n->visibile_impresa);
    }

    public function test_invia_alla_scuola(): void
    {
        $n = $this->nota($this->gestore, ['destinazione' => 'web']);

        $this->assertTrue((bool) $n->visibile_web);
        $this->assertFalse((bool) $n->visibile_impresa);
    }

    public function test_invia_alla_ditta(): void
    {
        $n = $this->nota($this->gestore, ['destinazione' => 'ditta']);

        $this->assertFalse((bool) $n->visibile_web);
        $this->assertTrue((bool) $n->visibile_impresa);
    }

    public function test_destinazione_sconosciuta_rifiutata(): void
    {
        $this->actingAs($this->gestore)->post(route('segnalazioni.nota', $this->s), ['testo' => 'x', 'destinazione' => 'tutti'])
            ->assertSessionHasErrors('destinazione');
    }

    public function test_pagina_vecchia_senza_destinazione(): void
    {
        $n = $this->nota($this->gestore, ['visibile_web' => '1']);

        $this->assertTrue((bool) $n->visibile_web);
    }

    public function test_composer_mostra_i_pulsanti(): void
    {
        $this->actingAs($this->gestore)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertSee('name="destinazione" value="comune"', false)
            ->assertSee('name="destinazione" value="web"', false)
            ->assertSee('name="destinazione" value="ditta"', false)
            ->assertSee('Nota interna')
            ->assertSee('Invia a chi ha segnalato')
            ->assertSee('Invia alla ditta')
            ->assertSee('parte subito un\'email', false)
            ->assertDontSee('x-model="chi"', false);
    }

    public function test_segnalante_ignora_destinazione(): void
    {
        $n = $this->nota($this->segnalatore, ['destinazione' => 'comune']);

        $this->assertTrue((bool) $n->visibile_web);
    }
}
