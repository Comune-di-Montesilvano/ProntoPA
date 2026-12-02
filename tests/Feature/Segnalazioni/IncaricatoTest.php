<?php

namespace Tests\Feature\Segnalazioni;

use App\Models\Appalto;
use App\Models\Impresa;
use App\Models\NotaSegnalazione;
use App\Models\RichiestaInformazioni;
use App\Models\Segnalazione;
use App\Models\Squadra;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use App\Notifications\NotaDaEsternoNotification;
use App\Notifications\RispostaInformazioniNotification;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** 1.0.23: i messaggi arrivano subito a chi ha la segnalazione in carico in quel momento. */
class IncaricatoTest extends TestCase
{
    use RefreshDatabase;

    private User $segnalante;

    private User $gestore;

    private User $supervisore;

    private User $operaio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        Notification::fake();

        $this->segnalante = $this->utente('segnalatore', ['auth_source' => 'ldap']);
        $this->gestore = $this->utente('gestore', ['gestore_tutte_tipologie' => true]);
        $this->supervisore = $this->utente('gestore', ['supervisore_segnalazioni' => true]);
        $this->operaio = $this->utente('operaio');
    }

    private function utente(string $ruolo, array $attributi = []): User
    {
        $u = User::factory()->create($attributi);
        $u->syncRoles([$ruolo]);

        return $u;
    }

    private function segnalazione(array $attributi): Segnalazione
    {
        $s = new Segnalazione($attributi + [
            'id_tipologia_segnalazione' => 1, 'id_utente_segnalazione' => $this->segnalante->id,
            'testo_segnalazione' => 'Telefoni fuori uso', 'flag_riservata' => false, 'flag_pubblicata' => false,
            'livello_priorita' => 2,
        ]);
        Segnalazione::$silenziaAvvisi = true;
        try {
            $s->save();
        } finally {
            Segnalazione::$silenziaAvvisi = false;
        }

        return $s;
    }

    private function passaggio(Segnalazione $s, int $stato, User $chi): void
    {
        StoricoStatoSegnalazione::create([
            'id_segnalazione' => $s->id_segnalazione, 'id_stato_segnalazione' => $stato,
            'id_utente' => $chi->id, 'id_utente_collegato' => 0, 'id_appalto' => 0,
        ]);
    }

    private function scrive(User $chi, Segnalazione $s, string $testo = 'Potete ricontrollare?'): void
    {
        $this->actingAs($chi)->post(route('segnalazioni.nota', $s), ['testo' => $testo])->assertRedirect();
    }

    /** @return array{0: Impresa, 1: Appalto, 2: User} */
    private function ditta(bool $attiva = true): array
    {
        $impresa = Impresa::create(['ragione_sociale' => 'Edil Adriatica', 'email' => 'ufficio@ediladriatica.it', 'attiva' => $attiva]);
        $appalto = Appalto::create(['descrizione' => 'Edile', 'id_impresa' => $impresa->id_impresa, 'valido' => true]);
        $persona = $this->utente('impresa', ['auth_source' => 'spid', 'id_impresa' => $impresa->id_impresa, 'email_verified_at' => now()]);

        return [$impresa, $appalto, $persona];
    }

    public function test_nota_scuola_stato_2_al_gestore(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 2, 'id_operatore_assegnato' => $this->gestore->id]);

        $this->scrive($this->segnalante, $s);

        Notification::assertSentTo($this->gestore, NotaDaEsternoNotification::class);
        Notification::assertNotSentTo($this->supervisore, NotaDaEsternoNotification::class);
    }

    public function test_nota_scuola_stato_3_all_operaio_non_al_gestore(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $this->operaio->id]);
        $this->passaggio($s, 3, $this->gestore);

        $this->scrive($this->segnalante, $s);

        Notification::assertSentTo($this->operaio, NotaDaEsternoNotification::class);
        Notification::assertNotSentTo($this->gestore, NotaDaEsternoNotification::class);
        Notification::assertNotSentTo($this->supervisore, NotaDaEsternoNotification::class);
    }

    public function test_nota_scuola_stato_3_squadra_al_caposquadra(): void
    {
        $capo = $this->utente('operaio');
        $squadra = Squadra::create(['nome' => 'Elettricisti', 'id_caposquadra' => $capo->id, 'attiva' => true]);
        $s = $this->segnalazione(['id_stato_segnalazione' => 3, 'id_squadra_assegnata' => $squadra->id_squadra]);

        $this->scrive($this->segnalante, $s);

        Notification::assertSentTo($capo, NotaDaEsternoNotification::class);
    }

    public function test_nota_scuola_stato_4_alla_ditta_e_diventa_visibile(): void
    {
        [, $appalto, $persona] = $this->ditta();
        $s = $this->segnalazione(['id_stato_segnalazione' => 4, 'id_appalto' => $appalto->id_appalto]);

        $this->scrive($this->segnalante, $s, 'Il centralino non squilla');

        Notification::assertSentTo($persona, NotaDaEsternoNotification::class);
        Notification::assertSentOnDemand(NotaDaEsternoNotification::class,
            fn ($n, $canali, AnonymousNotifiable $chi) => ($chi->routes['mail'] ?? null) === 'ufficio@ediladriatica.it');
        Notification::assertNotSentTo($this->supervisore, NotaDaEsternoNotification::class);
        $nota = NotaSegnalazione::where('testo', 'Il centralino non squilla')->sole();
        $this->assertTrue((bool) $nota->visibile_impresa);
        $this->actingAs($persona)->get(route('segnalazioni.show', $s))->assertOk()->assertSee('Il centralino non squilla');
    }

    public function test_nota_scuola_ditta_disattivata_va_al_comune(): void
    {
        [, $appalto] = $this->ditta(attiva: false);
        $s = $this->segnalazione(['id_stato_segnalazione' => 4, 'id_appalto' => $appalto->id_appalto]);

        $this->scrive($this->segnalante, $s);

        Notification::assertSentTo($this->supervisore, NotaDaEsternoNotification::class);
        $this->assertFalse((bool) NotaSegnalazione::sole()->visibile_impresa);
    }

    public function test_nota_scuola_stato_1_ai_gestori_della_tipologia(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 1]);

        $this->scrive($this->segnalante, $s);

        Notification::assertSentTo($this->gestore, NotaDaEsternoNotification::class);
        Notification::assertNotSentTo($this->supervisore, NotaDaEsternoNotification::class);
    }

    public function test_nota_scuola_stato_1_tipologia_orfana_ai_supervisori(): void
    {
        $this->gestore->forceFill(['gestore_tutte_tipologie' => false])->save();
        $s = $this->segnalazione(['id_stato_segnalazione' => 1]);

        $this->scrive($this->segnalante, $s);

        Notification::assertSentTo($this->supervisore, NotaDaEsternoNotification::class);
    }

    public function test_nota_operaio_al_gestore_che_ha_assegnato(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $this->operaio->id]);
        $this->passaggio($s, 3, $this->gestore);

        $this->scrive($this->operaio, $s, 'Serve un pezzo');

        Notification::assertSentTo($this->gestore, NotaDaEsternoNotification::class);
        Notification::assertNotSentTo($this->supervisore, NotaDaEsternoNotification::class);
    }

    public function test_risposta_informazioni_a_incaricato_e_a_chi_ha_chiesto(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 11, 'id_operatore_assegnato' => $this->operaio->id]);
        RichiestaInformazioni::create([
            'id_segnalazione' => $s->id_segnalazione, 'id_utente' => $this->gestore->id, 'testo' => 'Quale stanza?',
            'stato_precedente' => 3, 'termine_at' => now()->addDays(3), 'chiudi_senza_risposta' => false,
        ]);

        $this->scrive($this->segnalante, $s, 'Aula 12');

        Notification::assertSentToTimes($this->operaio, RispostaInformazioniNotification::class, 1);
        Notification::assertSentToTimes($this->gestore, RispostaInformazioniNotification::class, 1);
        Notification::assertNotSentTo($this->operaio, NotaDaEsternoNotification::class, 'niente doppione della risposta');
    }
}
