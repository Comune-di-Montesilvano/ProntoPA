<?php

namespace Tests\Feature;

use App\Jobs\TrovaIndirizzoLuogo;
use App\Models\AdesioneSegnalazione;
use App\Models\Segnalazione;
use App\Models\User;
use App\Notifications\NuovaSegnalazioneNotification;
use App\Services\Sedi\Geocoding;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DelegheFixture;
use Tests\TestCase;

/** 1.0.33: gestori, supervisori e operai segnalano un punto fuori dagli edifici; entro 30 m è un doppione. */
class SegnalazioneFuoriSedeTest extends TestCase
{
    use DelegheFixture, RefreshDatabase;

    private const LAT = 42.5098;

    private const LNG = 14.1443;

    private User $supervisore;

    private User $operaio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        Notification::fake();
        Queue::fake();
        $this->supervisore = $this->utente('gestore', ['supervisore_segnalazioni' => true, 'gestore_segnalazioni' => true]);
        $this->operaio = $this->utente('operaio');
    }

    private function utente(string $ruolo, array $attr = []): User
    {
        $u = User::factory()->create($attr + ['attivo' => true, 'auth_source' => 'ldap']);
        $u->assignRole($ruolo);

        return $u;
    }

    private function buca(array $attr = [], float $metriNord = 0, float $metriEst = 0): Segnalazione
    {
        return Segnalazione::factory()->create($attr + [
            'id_plesso' => 0, 'id_tipologia_segnalazione' => 1, 'id_stato_segnalazione' => 1, 'data_chiusura' => null,
            'id_utente_segnalazione' => $this->supervisore->id, 'flag_riservata' => true, // il default a DB: fuori dalle statistiche pubbliche
            'luogo_lat' => self::LAT + $metriNord / 111320,
            'luogo_lng' => self::LNG + $metriEst / (111320 * cos(deg2rad(self::LAT))),
        ]);
    }

    private function invia(User $u, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->post(route('segnalazioni.store'), $extra + [
            'dove' => 'luogo', 'luogo_lat' => self::LAT, 'luogo_lng' => self::LNG, 'id_tipologia_segnalazione' => 1,
            'titolo' => 'Buca nuova', 'testo_segnalazione' => 'Buca profonda.',
        ]);
    }

    private function nuova(): ?Segnalazione
    {
        return Segnalazione::where('titolo', 'Buca nuova')->first();
    }

    public function test_operaio_segnala_e_decide_l_ufficio(): void
    {
        $this->invia($this->operaio)->assertSessionHasNoErrors()->assertRedirect(route('segnalazioni.show', $this->nuova()));

        $s = $this->nuova();
        $this->assertSame(1, $s->statoEnum()->value);
        $this->assertTrue($s->isFuoriSede());
        $this->assertEqualsWithDelta(self::LAT, $s->posizione()['lat'], 0.000001);
        $this->assertTrue($this->operaio->can('view', $s), 'vede quello che ha segnalato');
        $this->assertFalse($this->operaio->can('comunicaFineLavori', $s));
        Queue::assertPushed(TrovaIndirizzoLuogo::class);
        Notification::assertSentTo($this->supervisore, NuovaSegnalazioneNotification::class);
        $this->get(route('segnalazioni.show', $s))->assertOk()->assertSee('Punto sulla mappa');
        $this->get(route('operaio.dashboard', ['tab' => 'segnalate']))->assertOk()->assertSee('Buca nuova');
        $this->get(route('operaio.dashboard'))->assertOk()->assertDontSee('Buca nuova');
    }

    public function test_me_ne_occupo_io_assegna_subito_all_operaio(): void
    {
        $this->invia($this->operaio, ['me_ne_occupo' => 1, 'luogo' => 'Via Vestina 12'])->assertSessionHasNoErrors();

        $s = $this->nuova();
        $this->assertSame(3, $s->statoEnum()->value);
        $this->assertSame($this->operaio->id, $s->id_operatore_assegnato);
        $this->assertTrue($this->operaio->can('comunicaFineLavori', $s));
        $this->assertTrue($this->supervisore->can('view', $s));
        Queue::assertNotPushed(TrovaIndirizzoLuogo::class);
        $this->get(route('segnalazioni.show', $s))->assertOk()->assertSee('Via Vestina 12');
    }

    public function test_me_ne_occupo_io_vale_solo_per_gli_operai(): void
    {
        $this->invia($this->supervisore, ['me_ne_occupo' => 1])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->nuova()->statoEnum()->value);
    }

    public function test_chi_ha_solo_segnalato_non_chiude_il_lavoro_di_un_altro(): void
    {
        $collega = $this->utente('operaio', ['name' => 'Piero Pittore']);
        $s = $this->buca(['id_utente_segnalazione' => $this->operaio->id, 'id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $collega->id]);

        $this->assertTrue($this->operaio->can('view', $s));
        foreach (['comunicaFineLavori', 'passa', 'rimanda'] as $azione) {
            $this->assertFalse($this->operaio->can($azione, $s), $azione);
        }
        $this->actingAs($this->operaio)->get(route('segnalazioni.show', $s))->assertOk()->assertSee('Ci lavora: Piero Pittore');
    }

    public function test_scuole_e_urp_restano_sugli_edifici(): void
    {
        $urp = $this->utente('segnalatore');
        $this->invia($urp)->assertSessionHasErrors('id_plesso');
        $this->assertFalse($this->utenteSpid()->can('createFuoriSede', Segnalazione::class));
        $this->assertNull($this->nuova());

        $this->actingAs($urp)->get(route('segnalazioni.create'))->assertOk()->assertDontSee('mappa-luogo');
        $this->actingAs($urp)->getJson(route('segnalazioni.cerca-luogo', ['q' => 'Via Roma']))->assertForbidden();
        $this->actingAs($this->operaio)->get(route('segnalazioni.create'))->assertOk()
            ->assertSee('mappa-luogo')->assertSee('In un edificio')->assertSee('Me ne occupo io');
        $this->actingAs($this->supervisore)->get(route('segnalazioni.create'))->assertOk()
            ->assertSee('In strada o altrove')->assertDontSee('Me ne occupo io');
    }

    public function test_senza_punto_non_parte(): void
    {
        $this->invia($this->operaio, ['luogo_lat' => '', 'luogo_lng' => ''])->assertSessionHasErrors('luogo_lat');
        $this->invia($this->operaio, ['luogo_lat' => 'abc'])->assertSessionHasErrors('luogo_lat');
    }

    public function test_entro_30_metri_e_un_doppione_oltre_no(): void
    {
        $vicina = $this->buca([], 20, 20); // ~28 m
        $this->assertSame([$vicina->id_segnalazione], Segnalazione::vicinoA(self::LAT, self::LNG)->pluck('id_segnalazione')->all());

        // L'operaio non la vedeva: il doppione si trova lo stesso.
        $this->invia($this->operaio)->assertSessionHasErrors('esistente');
        $this->actingAs($this->operaio)->getJson(route('segnalazioni.esistente', [
            'id_tipologia_segnalazione' => 1, 'luogo_lat' => self::LAT, 'luogo_lng' => self::LNG,
        ]))->assertOk()->assertJsonPath('esistente.id', $vicina->id_segnalazione);

        $this->invia($this->operaio, ['diversa_da' => $vicina->id_segnalazione])->assertSessionHasNoErrors();
        $this->assertSame($vicina->id_segnalazione, (int) $this->nuova()->id_segnalazione_correlata);
    }

    public function test_oltre_30_metri_o_altra_tipologia_o_chiusa_non_e_un_doppione(): void
    {
        $this->buca([], 25, 25); // ~35 m
        $this->buca(['id_tipologia_segnalazione' => 2]);
        $this->buca(['id_stato_segnalazione' => 7, 'data_chiusura' => now()]);

        $this->invia($this->operaio)->assertSessionHasNoErrors();
        $this->assertNotNull($this->nuova());
    }

    public function test_scrivere_sulla_buca_gia_segnalata_la_rende_visibile_all_operaio(): void
    {
        $s = $this->buca();
        $this->assertFalse($this->operaio->can('view', $s));

        $this->actingAs($this->operaio)->post(route('segnalazioni.aggiornamento', $s), ['testo' => 'Si è allargata'])
            ->assertRedirect(route('segnalazioni.show', $s));

        $this->assertTrue(AdesioneSegnalazione::where(['id_segnalazione' => $s->id_segnalazione, 'id_utente' => $this->operaio->id])->exists());
        $this->get(route('segnalazioni.show', $s))->assertOk();
    }

    /** La 1.0.33 non riconosceva come doppione le segnalazioni appena aperte dal form. */
    public function test_doppione_di_una_aperta_dal_form_da_un_altro(): void
    {
        $this->invia($this->supervisore)->assertSessionHasNoErrors();

        foreach ([$this->operaio, $this->supervisore] as $u) {
            $this->invia($u, ['titolo' => 'Di nuovo'])->assertSessionHasErrors('esistente');
        }
        $this->assertSame(1, Segnalazione::count());
    }

    public function test_luogo_in_elenco_gestione_anteprima_ed_export(): void
    {
        $s = $this->buca(['luogo' => 'Via Vestina 12', 'titolo' => 'Buca']);

        foreach (['', 'sede_tipologia', 'tipologia'] as $gruppo) {
            $this->actingAs($this->supervisore)->get(route('gestione.dashboard', ['gruppo' => $gruppo]))->assertOk()->assertSee('Via Vestina 12');
        }
        $this->get(route('gestione.dashboard', ['gruppo' => 'sede']))->assertSee('Strade e altri luoghi');
        $this->get(route('segnalazioni.anteprima', $s))->assertOk()->assertSee('Via Vestina 12');
        $this->get(route('segnalazioni.stampa', $s))->assertOk()->assertSee('Via Vestina 12');
        $this->get(route('segnalazioni.show', $s))->assertOk()->assertSee('mappa-segnalazione');
        $this->getJson(route('segnalazioni.candidati-accorpa', $this->buca([], 10)))->assertOk()
            ->assertJsonPath('0.id', $s->id_segnalazione)->assertJsonPath('0.sede', 'Via Vestina 12');
    }

    public function test_accorpa_multiplo_solo_entro_30_metri(): void
    {
        $a = $this->buca(['data_segnalazione' => now()->subDay()]);
        $b = $this->buca([], 10);
        $c = $this->buca([], 200);
        $accorpa = fn (array $ids) => $this->actingAs($this->supervisore)
            ->post(route('gestione.azioni-multiple'), ['operazione' => 'accorpa', 'ids' => $ids]);

        $accorpa([$a->id_segnalazione, $c->id_segnalazione]);
        $this->assertNull($c->fresh()->data_chiusura);
        $accorpa([$a->id_segnalazione, $b->id_segnalazione]);
        $this->assertSame($a->id_segnalazione, (int) $b->fresh()->id_segnalazione_madre);
    }

    public function test_indirizzo_dal_punto_solo_se_manca(): void
    {
        Http::fake(['nominatim.openstreetmap.org/reverse*' => Http::response(['address' => ['road' => 'Via Vestina', 'house_number' => '12', 'town' => 'Montesilvano']])]);
        $s = $this->buca();
        $scritto = $this->buca(['luogo' => 'Davanti al bar'], 100);

        (new TrovaIndirizzoLuogo($s->id_segnalazione))->handle(new Geocoding);
        (new TrovaIndirizzoLuogo($scritto->id_segnalazione))->handle(new Geocoding);

        $this->assertSame('Via Vestina 12, Montesilvano', $s->fresh()->luogo);
        $this->assertSame('Davanti al bar', $scritto->fresh()->luogo);
        Http::assertSentCount(1);
    }
}
