<?php

namespace Tests\Feature\Segnalazioni;

use App\Jobs\InviaRiepilogo;
use App\Models\Appalto;
use App\Models\AvvisoInAttesa;
use App\Models\Impostazione;
use App\Models\Impresa;
use App\Models\NotaSegnalazione;
use App\Models\Segnalazione;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use App\Support\Avvisi\ProssimoGiro;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** 1.0.24: rifiniture dopo la 1.0.23 (note eliminabili, ritmi degli avvisi in attesa, giri vicini). */
class MinorAvvisiNoteTest extends TestCase
{
    use RefreshDatabase;

    private User $gestore;

    private User $supervisore;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        Cache::flush();
        Notification::fake();
        $this->gestore = $this->utente('gestore', ['gestore_tutte_tipologie' => true]);
        $this->supervisore = $this->utente('gestore', ['supervisore_segnalazioni' => true]);
        Segnalazione::$silenziaAvvisi = true;
        $this->s = Segnalazione::factory()->create(['id_stato_segnalazione' => 2, 'id_operatore_assegnato' => $this->gestore->id]);
        Segnalazione::$silenziaAvvisi = false;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utente(string $ruolo, array $attributi = []): User
    {
        $u = User::factory()->create($attributi);
        $u->syncRoles([$ruolo]);

        return $u;
    }

    public function test_nota_di_un_passaggio_non_si_elimina(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:20');
        StoricoStatoSegnalazione::create([
            'id_segnalazione' => $this->s->id_segnalazione, 'id_stato_segnalazione' => 3,
            'id_utente' => $this->gestore->id, 'id_utente_collegato' => 0, 'id_appalto' => 0,
        ]);
        $motivo = NotaSegnalazione::create(['id_segnalazione' => $this->s->id_segnalazione, 'testo' => 'Serve la scala', 'id_utente' => $this->gestore->id]);
        Carbon::setTestNow('2026-12-15 11:00:00');
        $libera = NotaSegnalazione::create(['id_segnalazione' => $this->s->id_segnalazione, 'testo' => 'Sbagliata', 'id_utente' => $this->gestore->id]);

        $this->actingAs($this->gestore)->delete(route('segnalazioni.nota.elimina', [$this->s, $motivo]))->assertForbidden();
        $this->actingAs($this->gestore)->delete(route('segnalazioni.nota.elimina', [$this->s, $libera]))->assertRedirect();
    }

    public function test_conferma_email_anche_per_nota_interna_dell_operaio(): void
    {
        $operaio = $this->utente('operaio');
        NotaSegnalazione::create(['id_segnalazione' => $this->s->id_segnalazione, 'testo' => 'Pezzo ordinato', 'id_utente' => $operaio->id]);

        $this->actingAs($this->supervisore)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertSee('la nota sparisce solo dalla scheda')
            ->assertDontSee('Eliminare la nota?');
    }

    public function test_nota_eliminata_non_conta_come_attivita(): void
    {
        $this->s->forceFill(['data_segnalazione' => Carbon::parse('2026-11-01 09:00')])->save();
        Carbon::setTestNow('2026-12-10 09:00');
        NotaSegnalazione::create(['id_segnalazione' => $this->s->id_segnalazione, 'testo' => '', 'id_utente' => $this->gestore->id,
            'eliminata_at' => now(), 'eliminata_da' => $this->gestore->id]);

        $this->assertTrue($this->s->fresh()->ultimaAttivita()->lt(Carbon::parse('2026-12-01')));
    }

    private function riga(string $categoria, string $ritmo, string $id): void
    {
        AvvisoInAttesa::create([
            'id_notifica' => $id, 'destinatario_tipo' => 'utente', 'id_utente' => $this->gestore->id, 'email' => '',
            'categoria' => $categoria, 'ritmo' => $ritmo, 'id_segnalazione' => $this->s->id_segnalazione,
            'tipo' => 'X', 'notifica' => 'x', 'tentativi' => 0,
        ]);
    }

    private function orario(): void
    {
        foreach (['lun', 'mar', 'mer', 'gio', 'ven'] as $g) {
            Impostazione::set("orario_$g", '08:00-17:00');
        }
        Impostazione::set('digest_ora', '07:30');
        Impostazione::set('avvisi_ora_pomeriggio', '14:00');
    }

    public function test_righe_in_attesa_seguono_il_ritmo_attuale(): void
    {
        Queue::fake();
        $this->orario();
        Impostazione::set('avvisi_ritmo_nuove', 'due_ore');
        $this->riga('lavoro', 'giorno', 'a1');     // categoria ora immediata, salvata «giorno» prima della 1.0.23
        $this->riga('nuove', 'giorno', 'a2');      // salvata da un worker vecchio durante il rilascio
        $this->riga('esiti', 'due_ore', 'a3');     // esiti configurati due volte al giorno: aspetta
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00', 'Europe/Rome'));

        $this->artisan('avvisi:invia')->assertSuccessful();

        Queue::assertPushed(InviaRiepilogo::class, 1);
        $this->assertSame(['a1', 'a2'], AvvisoInAttesa::whereNotNull('giro')->orderBy('id_notifica')->pluck('id_notifica')->all());
        $this->assertSame('due_volte', AvvisoInAttesa::where('id_notifica', 'a3')->value('ritmo'));
    }

    public function test_niente_giro_due_ore_a_ridosso_del_mattino(): void
    {
        $this->orario();
        Impostazione::set('digest_ora', '08:10');
        $giri = ProssimoGiro::daImpostazioni();
        $alle = fn (string $ora) => Carbon::parse("2026-12-15 $ora", 'Europe/Rome');

        $this->assertSame([], $giri->giriAl($alle('08:00')));
        $this->assertSame(['giorno', 'due_volte', 'due_ore'], $giri->giriAl($alle('08:15')));
        $this->assertSame(['due_ore'], $giri->giriAl($alle('10:00')));
    }

    public function test_ditta_disattivata_niente_pulsante_ne_visibilita(): void
    {
        $impresa = Impresa::create(['ragione_sociale' => 'Edil Chiusa', 'attiva' => false]);
        $appalto = Appalto::create(['descrizione' => 'E', 'id_impresa' => $impresa->id_impresa, 'valido' => true]);
        $this->s->update(['id_appalto' => $appalto->id_appalto, 'id_stato_segnalazione' => 4]);

        $this->actingAs($this->gestore)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertDontSee('name="destinazione" value="ditta"', false);
        $this->actingAs($this->gestore)->post(route('segnalazioni.nota', $this->s), ['testo' => 'Per la ditta', 'destinazione' => 'ditta'])->assertRedirect();
        $this->assertFalse((bool) NotaSegnalazione::where('testo', 'Per la ditta')->sole()->visibile_impresa);
    }
}
