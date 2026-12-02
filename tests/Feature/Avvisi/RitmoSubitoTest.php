<?php

namespace Tests\Feature\Avvisi;

use App\Models\AvvisoInAttesa;
use App\Models\Azione;
use App\Models\Impostazione;
use App\Models\Segnalazione;
use App\Models\User;
use App\Notifications\NuovaSegnalazioneNotification;
use App\Notifications\OperatoreAssegnatoNotification;
use App\Notifications\SegnalazioneStatoCambiato;
use App\Support\Avvisi\Categorie;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** 1.0.23: il lavoro in corso parte subito; in riepilogo solo nuove (non urgenti), esiti e ritardi. */
class RitmoSubitoTest extends TestCase
{
    use RefreshDatabase;

    private User $gestore;

    /** @var list<string> */
    private array $partite = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        $this->gestore = User::factory()->create(['auth_source' => 'ldap']);
        $this->gestore->syncRoles(['gestore']);
        Mail::fake();
        Http::fake();
        Event::listen(NotificationSent::class, function (NotificationSent $e) {
            $this->partite[] = class_basename($e->notification).':'.$e->channel;
        });
    }

    private function segnalazione(array $attributi = []): Segnalazione
    {
        $s = new Segnalazione($attributi + [
            'id_tipologia_segnalazione' => 1, 'id_utente_segnalazione' => $this->gestore->id,
            'testo_segnalazione' => 'Guasto', 'flag_riservata' => false, 'flag_pubblicata' => false,
            'id_stato_segnalazione' => 2, 'livello_priorita' => 2,
        ]);
        Segnalazione::$silenziaAvvisi = true;
        try {
            $s->save();
        } finally {
            Segnalazione::$silenziaAvvisi = false;
        }

        return $s;
    }

    public function test_categorie_immediate_partono_subito(): void
    {
        $operaio = User::factory()->create();
        $operaio->syncRoles(['operaio']);
        $s = $this->segnalazione(['id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $operaio->id]);

        $operaio->notify(new OperatoreAssegnatoNotification($s, Azione::query()->firstOrFail(), $this->gestore));

        $this->assertDatabaseCount('avvisi_in_attesa', 0);
        $this->assertContains('OperatoreAssegnatoNotification:mail', $this->partite);
    }

    public function test_nuova_media_va_in_riepilogo_due_ore(): void
    {
        $s = $this->segnalazione(['livello_priorita' => 2, 'id_stato_segnalazione' => 1]);

        $this->gestore->notify(new NuovaSegnalazioneNotification($s));

        $riga = AvvisoInAttesa::sole();
        $this->assertSame('nuove', $riga->categoria);
        $this->assertSame('due_ore', $riga->ritmo);
        $this->assertSame([], $this->partite);
    }

    public function test_nuova_alta_e_critica_partono_subito(): void
    {
        foreach ([3, 4] as $priorita) {
            $s = $this->segnalazione(['livello_priorita' => $priorita, 'id_stato_segnalazione' => 1]);
            $this->gestore->notify(new NuovaSegnalazioneNotification($s));
        }

        $this->assertDatabaseCount('avvisi_in_attesa', 0);
        $this->assertCount(2, array_filter($this->partite, fn ($p) => $p === 'NuovaSegnalazioneNotification:mail'));
    }

    public function test_stato_cambiato_non_terminale_subito_terminale_riepilogo(): void
    {
        $azione = Azione::query()->firstOrFail();

        $aperta = $this->segnalazione(['id_stato_segnalazione' => 2]);
        $this->gestore->notify(new SegnalazioneStatoCambiato($aperta, $azione, $this->gestore));
        $this->assertDatabaseCount('avvisi_in_attesa', 0);

        $chiusa = $this->segnalazione(['id_stato_segnalazione' => 7]);
        $this->gestore->notify(new SegnalazioneStatoCambiato($chiusa, $azione, $this->gestore));
        $riga = AvvisoInAttesa::sole();
        $this->assertSame('esiti', $riga->categoria);
        $this->assertSame('due_volte', $riga->ritmo);
    }

    public function test_valore_salvato_non_valido_usa_default(): void
    {
        Impostazione::set('avvisi_ritmo_nuove', 'ora');

        $this->assertSame('due_ore', Categorie::ritmo('nuove'));
        $this->assertSame('subito', Categorie::ritmo('lavoro'));
    }
}
