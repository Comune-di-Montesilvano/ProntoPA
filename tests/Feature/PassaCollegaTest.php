<?php

namespace Tests\Feature;

use App\Models\Impostazione;
use App\Models\NotaSegnalazione;
use App\Models\Segnalazione;
use App\Models\Squadra;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use App\Notifications\OperatoreAssegnatoNotification;
use App\Services\Segnalazioni\PassaCollega;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** 1.0.33: l'operaio passa il suo lavoro a un collega, dalla scheda e dal bot. */
class PassaCollegaTest extends TestCase
{
    use RefreshDatabase;

    private User $olga;

    private User $piero;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class]);
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        Notification::fake();
        $this->olga = $this->utente('operaio', ['name' => 'Olga Operaia', 'telegram_chat_id' => '100']);
        $this->piero = $this->utente('operaio', ['name' => 'Piero Pittore']);
        $this->s = Segnalazione::factory()->create([
            'id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $this->olga->id,
            'data_scadenza_sla' => now()->addDays(3)->startOfMinute(),
        ]);
    }

    private function utente(string $ruolo, array $attr = []): User
    {
        $u = User::factory()->create($attr + ['attivo' => true]);
        $u->assignRole($ruolo);

        return $u;
    }

    public function test_passa_il_lavoro_con_nota_storico_e_avviso(): void
    {
        $scadenza = $this->s->data_scadenza_sla;

        $this->actingAs($this->olga)->post(route('segnalazioni.passa', $this->s), ['id_collega' => $this->piero->id, 'nota' => 'Serve la scala lunga'])
            ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();

        $this->s->refresh();
        $this->assertSame($this->piero->id, $this->s->id_operatore_assegnato);
        $this->assertSame(3, $this->s->statoEnum()->value);
        $this->assertTrue($scadenza->equalTo($this->s->data_scadenza_sla));
        $storico = StoricoStatoSegnalazione::where('id_segnalazione', $this->s->id_segnalazione)->latest('id')->first();
        $this->assertSame([$this->olga->id, $this->piero->id], [(int) $storico->id_utente, (int) $storico->id_utente_collegato]);
        $nota = NotaSegnalazione::where('id_segnalazione', $this->s->id_segnalazione)->sole();
        $this->assertFalse((bool) $nota->visibile_web);
        Notification::assertSentTo($this->piero, OperatoreAssegnatoNotification::class,
            fn ($n) => $n->nota === 'Serve la scala lunga' && str_contains((string) $n->toMail($this->piero)->render(), 'Nota di Olga Operaia'));

        $this->assertFalse($this->olga->can('view', $this->s));
        $this->assertTrue($this->piero->can('passa', $this->s));
    }

    public function test_scheda_offre_il_pannello_coi_soli_operai_attivi(): void
    {
        $this->utente('operaio', ['name' => 'Dismesso Rossi', 'attivo' => false]);
        $this->utente('gestore', ['name' => 'Gino Gestore']);

        $this->actingAs($this->olga)->get(route('segnalazioni.show', $this->s))
            ->assertOk()->assertSee('Passa a un collega')->assertSee('Piero Pittore')
            ->assertDontSee('Dismesso Rossi')->assertDontSee('Gino Gestore');
    }

    public function test_non_si_prende_il_lavoro_di_un_altro_e_non_si_passa_a_chi_non_e_operaio(): void
    {
        $gestore = $this->utente('gestore');

        $this->actingAs($this->piero)->post(route('segnalazioni.passa', $this->s), ['id_collega' => $this->piero->id])->assertForbidden();
        $this->actingAs($this->olga)->post(route('segnalazioni.passa', $this->s), ['id_collega' => $gestore->id])->assertSessionHasErrors('id_collega');
        $this->assertSame($this->olga->id, $this->s->fresh()->id_operatore_assegnato);
        Notification::assertNothingSentTo($gestore);
    }

    public function test_lavoro_cambiato_di_mano_nel_frattempo(): void
    {
        $vecchia = $this->s->fresh();
        $terzo = $this->utente('operaio');
        $this->s->update(['id_operatore_assegnato' => $terzo->id]);

        $this->expectException(ValidationException::class);
        app(PassaCollega::class)->passa($vecchia, $this->olga, $this->piero->id);
    }

    public function test_la_squadra_resta_solo_se_il_collega_ne_fa_parte(): void
    {
        Impostazione::set('squadre_enabled', true);
        $squadra = Squadra::create(['nome' => 'Edile', 'id_caposquadra' => $this->olga->id, 'attiva' => true]);
        $squadra->membri()->attach([$this->olga->id, $this->piero->id]);
        $esterno = $this->utente('operaio');
        $this->s->update(['id_squadra_assegnata' => $squadra->id_squadra]);

        app(PassaCollega::class)->passa($this->s->fresh(), $this->olga, $this->piero->id);
        $this->assertSame($squadra->id_squadra, (int) $this->s->fresh()->id_squadra_assegnata);

        app(PassaCollega::class)->passa($this->s->fresh(), $this->piero, $esterno->id);
        $this->assertNull($this->s->fresh()->id_squadra_assegnata);
    }

    public function test_dal_bot(): void
    {
        $this->olga->forceFill(['telegram_chat_id' => '100'])->save();
        Impostazione::set('telegram_bot_token', '123:abc');
        Impostazione::set('telegram_webhook_secret', 's');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $id = $this->s->id_segnalazione;
        $premi = fn (string $dati) => $this->postJson('/api/telegram/webhook',
            ['callback_query' => ['id' => 'cb', 'data' => $dati, 'message' => ['chat' => ['id' => '100']]]],
            ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();

        $premi("apri:$id");
        $premi("pas:$id:0");
        $tasti = Http::recorded()->flatMap(fn ($c) => collect($c[0]['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->pluck('callback_data'));
        $this->assertTrue($tasti->contains("pas:$id:0"));
        $this->assertTrue($tasti->contains("psc:$id:{$this->piero->id}"));

        $premi("psc:$id:{$this->piero->id}");
        $this->assertSame($this->piero->id, $this->s->fresh()->id_operatore_assegnato);
        Notification::assertSentTo($this->piero, OperatoreAssegnatoNotification::class);
    }
}
