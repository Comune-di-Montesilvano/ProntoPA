<?php

namespace Tests\Feature;

use App\Models\Impostazione;
use App\Models\Istituto;
use App\Models\Plesso;
use App\Models\Segnalazione;
use App\Models\User;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** 1.0.34: immobili e impianti letti da UtenzePA, conteggi delle aperte per le sue schede. */
class UtenzePaTest extends TestCase
{
    use RefreshDatabase;

    private const SEGRETO = 'segreto-condiviso-di-almeno-32-caratteri';

    private const FONTANA = ['type' => 'plant', 'id' => 9, 'name' => 'Fontana di piazza Diaz', 'kind' => 'Fontana',
        'code' => 'fon_9', 'address' => 'Piazza Diaz', 'lat' => 42.51, 'lng' => 14.14, 'active' => true];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        Notification::fake();
        Queue::fake();
        Impostazione::set('utenzepa_url', 'https://utenze.test/');
        Impostazione::set('utenzepa_token', self::SEGRETO);
        $this->admin = User::factory()->create(['attivo' => true, 'auth_source' => 'ldap']);
        $this->admin->assignRole('admin');
    }

    private function sede(array $attr = []): Plesso
    {
        $ente = Istituto::create(['descrizione' => 'IC Rodari', 'id_categoria' => \App\Models\CategoriaEnte::perImportMiur()->id_categoria, 'attivo' => true]);

        return Plesso::create($attr + ['id_istituto' => $ente->id_istituto, 'nome' => 'Rodari infanzia', 'indirizzo' => 'Via Costa',
            'latitudine' => 42.52, 'longitudine' => 14.15]);
    }

    private function segnalazione(array $attr = []): Segnalazione
    {
        return Segnalazione::factory()->create($attr + ['id_plesso' => 0, 'id_tipologia_segnalazione' => 1, 'id_stato_segnalazione' => 1,
            'data_chiusura' => null, 'id_utente_segnalazione' => $this->admin->id, 
            'luogo_lat' => 42.51, 'luogo_lng' => 14.14]);
    }

    private function suFontana(array $attr = []): Segnalazione
    {
        return $this->segnalazione($attr + ['utenzepa_tipo' => 'plant', 'utenzepa_id' => 9, 'utenzepa_nome' => 'Fontana di piazza Diaz']);
    }

    private function conteggio(string $oggetto, ?string $segreto = self::SEGRETO): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/patrimonio/{$oggetto}/segnalazioni-aperte", $segreto === null ? [] : ['Authorization' => "Bearer {$segreto}"]);
    }

    private function invia(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->post(route('segnalazioni.store'), $extra + [
            'dove' => 'luogo', 'luogo_lat' => 42.51, 'luogo_lng' => 14.14, 'id_tipologia_segnalazione' => 1,
            'titolo' => 'Fontana ferma', 'testo_segnalazione' => 'Non esce acqua.', 'utenzepa_tipo' => 'plant', 'utenzepa_id' => 9,
        ]);
    }

    public function test_conteggio_per_tipologia_senza_chiuse(): void
    {
        $this->suFontana();
        $this->suFontana();
        $this->suFontana(['id_tipologia_segnalazione' => 2]);
        $this->suFontana(['data_chiusura' => now()]);
        $this->suFontana(['utenzepa_id' => 10]);
        $this->suFontana(['utenzepa_tipo' => 'asset']);

        $r = $this->conteggio('plant/9')->assertOk()->assertJsonPath('aperte', 3)
            ->assertJsonPath('url', route('gestione.dashboard', ['patrimonio' => 'plant-9']));
        $this->assertSame([2, 1], array_column($r->json('tipologie'), 'aperte'));
        $this->conteggio('plant/77')->assertOk()->assertJsonPath('aperte', 0)->assertJsonPath('tipologie', []);
    }

    public function test_immobile_conta_anche_le_sedi_abbinate(): void
    {
        $sede = $this->sede(['utenzepa_id' => 4, 'utenzepa_nome' => 'Scuola via Costa']);
        $this->segnalazione(['id_plesso' => $sede->id_plesso, 'luogo_lat' => null, 'luogo_lng' => null]);
        $this->segnalazione(['utenzepa_tipo' => 'asset', 'utenzepa_id' => 4]);

        $this->conteggio('asset/4')->assertJsonPath('aperte', 2);
        $this->conteggio('plant/4')->assertJsonPath('aperte', 0);
    }

    public function test_conteggio_solo_col_segreto(): void
    {
        $this->conteggio('plant/9', null)->assertUnauthorized();
        $this->conteggio('plant/9', 'sbagliato')->assertUnauthorized();
        $this->conteggio('utenza/9')->assertNotFound();

        Impostazione::set('utenzepa_token', 'corto');
        $this->conteggio('plant/9', 'corto')->assertNotFound();
        Impostazione::set('utenzepa_token', '');
        $this->conteggio('plant/9', '')->assertNotFound();
    }

    public function test_apre_su_un_impianto_col_nome_di_utenzepa(): void
    {
        Http::fake(['utenze.test/api/v1/integration/places/plant/9' => Http::response(self::FONTANA)]);

        $this->invia(['utenzepa_etichetta' => 'Nome falso'])->assertSessionHasNoErrors();

        $s = Segnalazione::where('titolo', 'Fontana ferma')->firstOrFail();
        $this->assertSame(['plant', 9, 'Fontana di piazza Diaz'], [$s->utenzepa_tipo, $s->utenzepa_id, $s->utenzepa_nome]);
        $this->assertSame('Fontana di piazza Diaz — Piazza Diaz', $s->doveLeggibile());
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::SEGRETO));
        $this->get(route('segnalazioni.show', $s))->assertOk()->assertSee('Impianto del comune (UtenzePA)');
    }

    public function test_utenzepa_non_risponde_niente_segnalazione_a_meta(): void
    {
        Http::fake(['*' => Http::response(null, 500)]);

        $this->invia()->assertSessionHasErrors('utenzepa_id');
        $this->assertSame(0, Segnalazione::count());
    }

    public function test_stesso_oggetto_doppione_oggetti_diversi_no(): void
    {
        Http::fake(['*' => Http::response(self::FONTANA)]);
        $altra = $this->suFontana(['utenzepa_id' => 10]);
        $this->invia()->assertSessionHasNoErrors();

        // Stessa fontana, punto a più di 30 metri: resta un doppione.
        $this->invia(['titolo' => 'Di nuovo', 'luogo_lat' => 42.52])->assertSessionHasErrors('esistente');
        $this->assertNull($altra->refresh()->data_chiusura);

        // Senza oggetto, la buca nello stesso punto vale ancora i 30 metri.
        $this->segnalazione(['id_tipologia_segnalazione' => 2]);
        $this->invia(['titolo' => 'Altra tipologia', 'id_tipologia_segnalazione' => 2])->assertSessionHasErrors('esistente');
    }

    public function test_ricerca_riporta_alla_sede_abbinata(): void
    {
        $sede = $this->sede(['utenzepa_id' => 4]);
        Http::fake(['*' => Http::response([self::FONTANA, ['type' => 'asset', 'id' => 4, 'name' => 'Scuola'] + self::FONTANA, ['rotto' => true]])]);

        $this->actingAs($this->admin)->getJson(route('segnalazioni.cerca-patrimonio', ['q' => 'diaz']))->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.sede', null)->assertJsonPath('0.tipo_nome', 'Fontana')
            ->assertJsonPath('1.sede.id', (string) $sede->id_plesso);
    }

    public function test_ricerca_non_disponibile_o_non_permessa(): void
    {
        Http::fake(['*' => Http::response('', 401)]);
        $this->actingAs($this->admin)->getJson(route('segnalazioni.cerca-patrimonio', ['q' => 'x']))->assertStatus(503);

        $urp = User::factory()->create(['attivo' => true, 'auth_source' => 'ldap']);
        $urp->assignRole('segnalatore');
        $this->actingAs($urp)->getJson(route('segnalazioni.cerca-patrimonio', ['q' => 'x']))->assertForbidden();
    }

    public function test_elenco_filtrato_dal_link(): void
    {
        $sua = $this->suFontana(['titolo' => 'Fontana che perde']);
        $this->segnalazione(['titolo' => 'Buca lontana']);

        $this->actingAs($this->admin)->get(route('gestione.dashboard', ['patrimonio' => 'plant-9']))->assertOk()
            ->assertSee($sua->titolo)->assertDontSee('Buca lontana')->assertSee('Su: Fontana di piazza Diaz');
        $this->get(route('gestione.dashboard', ['patrimonio' => 'altro']))->assertOk()->assertSee('Buca lontana');
    }

    public function test_form_mostra_la_ricerca_solo_se_configurato(): void
    {
        $this->actingAs($this->admin)->get(route('segnalazioni.create'))->assertSee('id="patrimonio-q"', false);
        Impostazione::set('utenzepa_url', '');
        $this->get(route('segnalazioni.create'))->assertDontSee('id="patrimonio-q"', false);
    }

    public function test_abbinamento_proposto_e_salvato(): void
    {
        $sede = $this->sede();
        $immobile = ['type' => 'asset', 'id' => 4, 'name' => 'Scuola Rodari', 'lat' => 42.5201, 'lng' => 14.15] + self::FONTANA;
        Http::fake(['*' => Http::response([$immobile, ['id' => 5, 'name' => 'Cimitero', 'lat' => 42.6] + $immobile])]);

        $this->actingAs($this->admin)->get(route('admin.enti.utenzepa'))->assertOk()
            ->assertSee('Proposta da confermare')->assertSee('Scuola Rodari');
        $this->assertNull($sede->refresh()->utenzepa_id);

        $this->patch(route('admin.enti.utenzepa.update'), ['sedi' => [$sede->id_plesso => 4]])->assertSessionHas('success');
        $this->assertSame([4, 'Scuola Rodari'], [$sede->refresh()->utenzepa_id, $sede->utenzepa_nome]);

        // Immobile sconosciuto a UtenzePA: ignorato; vuoto: abbinamento tolto.
        $this->patch(route('admin.enti.utenzepa.update'), ['sedi' => [$sede->id_plesso => 999]]);
        $this->assertSame(4, $sede->refresh()->utenzepa_id);
        $this->patch(route('admin.enti.utenzepa.update'), ['sedi' => [$sede->id_plesso => '']]);
        $this->assertNull($sede->refresh()->utenzepa_id);
    }

    public function test_prova_della_pagina_integrazioni(): void
    {
        Http::fake(['*' => Http::response([])]);
        $this->actingAs($this->admin)->get(route('admin.integrazioni'))->assertOk()->assertSee('UtenzePA');
        $this->post(route('admin.integrazioni.prova', 'utenzepa'))->assertSessionHas('success');
    }
}
