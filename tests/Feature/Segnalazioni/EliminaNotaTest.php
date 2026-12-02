<?php

namespace Tests\Feature\Segnalazioni;

use App\Models\AvvisoInAttesa;
use App\Models\NotaSegnalazione;
use App\Models\NotificaSegnalazione;
use App\Models\RichiestaInformazioni;
use App\Models\Segnalazione;
use App\Models\User;
use App\Notifications\NuovaNotaSegnalazione;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** 1.0.23: una nota scritta per sbaglio si elimina; il comune vede che c'era, gli altri no. */
class EliminaNotaTest extends TestCase
{
    use RefreshDatabase;

    private User $gestore;

    private User $altroGestore;

    private User $supervisore;

    private User $segnalante;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        Notification::fake();
        $this->gestore = $this->utente('gestore', ['name' => 'Anna Gestore', 'gestore_tutte_tipologie' => true]);
        $this->altroGestore = $this->utente('gestore', ['gestore_tutte_tipologie' => true]);
        $this->supervisore = $this->utente('gestore', ['name' => 'Sara Super', 'supervisore_segnalazioni' => true]);
        $this->segnalante = $this->utente('segnalatore', ['auth_source' => 'ldap']);
        Segnalazione::$silenziaAvvisi = true;
        $this->s = Segnalazione::factory()->create([
            'id_utente_segnalazione' => $this->segnalante->id, 'id_stato_segnalazione' => 2, 'id_operatore_assegnato' => $this->gestore->id,
        ]);
        Segnalazione::$silenziaAvvisi = false;
    }

    private function utente(string $ruolo, array $attributi = []): User
    {
        $u = User::factory()->create($attributi);
        $u->syncRoles([$ruolo]);

        return $u;
    }

    private function nota(User $autore, string $testo, array $altro = []): NotaSegnalazione
    {
        return NotaSegnalazione::create($altro + [
            'id_segnalazione' => $this->s->id_segnalazione, 'testo' => $testo, 'id_utente' => $autore->id,
            'visibile_web' => false, 'visibile_impresa' => false,
        ]);
    }

    private function elimina(User $chi, NotaSegnalazione $n): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($chi)->delete(route('segnalazioni.nota.elimina', [$this->s, $n]));
    }

    public function test_autore_elimina_la_propria_nota(): void
    {
        $n = $this->nota($this->gestore, 'Scritta nella segnalazione sbagliata');

        $this->elimina($this->gestore, $n)->assertRedirect()->assertSessionHas('success', 'Nota eliminata.');

        $n->refresh();
        $this->assertNotNull($n->eliminata_at);
        $this->assertSame('', $n->testo);
        $this->assertSame($this->gestore->id, (int) $n->eliminata_da);
        $this->actingAs($this->gestore)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertSee('ha eliminato una nota')
            ->assertDontSee('Scritta nella segnalazione sbagliata');
    }

    public function test_scuola_non_vede_ne_nota_ne_traccia(): void
    {
        $n = $this->nota($this->gestore, 'Messaggio per la scuola', ['visibile_web' => true]);
        $this->elimina($this->gestore, $n)->assertRedirect();

        $this->actingAs($this->segnalante)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertDontSee('ha eliminato una nota')
            ->assertDontSee('Messaggio per la scuola');
    }

    public function test_altro_gestore_non_supervisore_non_puo(): void
    {
        $n = $this->nota($this->gestore, 'Mia');

        $this->elimina($this->altroGestore, $n)->assertForbidden();
        $this->assertNull($n->fresh()->eliminata_at);
    }

    public function test_supervisore_elimina_nota_altrui(): void
    {
        $n = $this->nota($this->gestore, 'Di Anna');

        $this->elimina($this->supervisore, $n)->assertRedirect();
        $this->assertNotNull($n->fresh()->eliminata_at);
    }

    public function test_nota_di_altra_segnalazione_404(): void
    {
        Segnalazione::$silenziaAvvisi = true;
        $altra = Segnalazione::factory()->create(['id_stato_segnalazione' => 2]);
        Segnalazione::$silenziaAvvisi = false;
        $n = NotaSegnalazione::create(['id_segnalazione' => $altra->id_segnalazione, 'testo' => 'x', 'id_utente' => $this->gestore->id]);

        $this->actingAs($this->gestore)->delete(route('segnalazioni.nota.elimina', [$this->s, $n]))->assertNotFound();
    }

    public function test_note_di_sistema_e_integrazione_non_eliminabili(): void
    {
        $scadenza = $this->nota($this->gestore, 'Scadenza spostata al 10/12: ferie', ['origine' => NotaSegnalazione::ORIGINE_SCADENZA]);
        $integrazione = $this->nota($this->segnalante, 'Anche il secondo piano', ['origine' => NotaSegnalazione::ORIGINE_INTEGRAZIONE]);
        $sistema = NotaSegnalazione::create(['id_segnalazione' => $this->s->id_segnalazione, 'testo' => 'Archiviata', 'id_utente' => 0]);

        foreach ([$scadenza, $integrazione, $sistema] as $n) {
            $this->elimina($this->supervisore, $n)->assertForbidden();
        }
        $this->actingAs($this->supervisore)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertDontSee('note/'.$scadenza->id_nota, false)
            ->assertDontSee('note/'.$integrazione->id_nota, false);
    }

    public function test_link_elimina_con_conferma(): void
    {
        $interna = $this->nota($this->gestore, 'Interna');
        $esterna = $this->nota($this->gestore, 'Esterna', ['visibile_web' => true]);

        $this->actingAs($this->gestore)->get(route('segnalazioni.show', $this->s))->assertOk()
            ->assertSee(route('segnalazioni.nota.elimina', [$this->s, $interna]), false)
            ->assertSee(route('segnalazioni.nota.elimina', [$this->s, $esterna]), false)
            ->assertSee('Eliminare la nota?')
            ->assertSee('la nota sparisce solo dalla scheda');
    }

    public function test_eliminare_la_risposta_non_riapre_la_richiesta(): void
    {
        $risposta = $this->nota($this->segnalante, 'Aula 12', ['visibile_web' => true]);
        $richiesta = RichiestaInformazioni::create([
            'id_segnalazione' => $this->s->id_segnalazione, 'id_utente' => $this->gestore->id, 'testo' => 'Quale aula?',
            'stato_precedente' => 2, 'termine_at' => now()->addDays(3), 'chiudi_senza_risposta' => false,
            'esito' => 'risposta', 'conclusa_at' => now(), 'id_nota_risposta' => $risposta->id_nota,
        ]);
        $esito = $richiesta->fresh()->esito;

        $this->elimina($this->segnalante, $risposta)->assertRedirect();

        $this->assertSame($esito, $richiesta->fresh()->esito);
        $this->assertSame(\App\Enums\SegnalazioneStato::IN_CARICO, $this->s->fresh()->statoEnum());
    }

    public function test_avviso_in_attesa_della_nota_eliminata_non_parte(): void
    {
        $n = $this->nota($this->gestore, 'Per la squadra');
        AvvisoInAttesa::create([
            'id_segnalazione' => $this->s->id_segnalazione, 'tipo' => NuovaNotaSegnalazione::class, 'categoria' => 'esiti',
            'ritmo' => 'due_ore', 'destinatario_tipo' => 'utente', 'id_utente' => $this->supervisore->id, 'email' => '',
            'id_notifica' => 'x-1', 'notifica' => serialize(new NuovaNotaSegnalazione($this->s, $n)),
        ]);
        $this->assertNotEmpty(NotificaSegnalazione::inAttesaPer($this->s));

        $this->elimina($this->gestore, $n)->assertRedirect();

        $this->assertSame([], NotificaSegnalazione::inAttesaPer($this->s));
    }
}
