<?php

namespace Tests\Feature;

use App\Models\Segnalazione;
use App\Models\User;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tasto indietro della scheda: pagina di partenza, anche dopo un'azione; altrimenti l'elenco, mai la home admin. */
class IndietroSchedaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->s = Segnalazione::factory()->create(['id_stato_segnalazione' => 2]);
    }

    private function indietro(?string $referer): string
    {
        $richiesta = $this->actingAs($this->admin);
        if ($referer !== null) {
            $richiesta = $richiesta->withHeader('referer', $referer);
        }
        $html = $richiesta->get(route('segnalazioni.show', $this->s))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<a href="([^"]+)"[^>]*aria-label="Torna indietro"#', (string) $html, $m));

        return html_entity_decode($m[1]);
    }

    public function test_senza_pagina_di_partenza_torna_all_elenco_non_allo_stato_del_sistema(): void
    {
        $this->assertSame(route('gestione.dashboard'), $this->indietro(null));
    }

    public function test_dopo_un_azione_torna_ancora_all_elenco_con_i_filtri(): void
    {
        $elenco = route('gestione.dashboard', ['filtro' => 'mie', 'page' => 2]);
        $this->assertSame($elenco, $this->indietro($elenco));

        // Dopo un'azione la pagina precedente è la scheda stessa: resta l'elenco di partenza.
        $this->assertSame($elenco, $this->indietro(route('segnalazioni.show', $this->s)));
    }
}
