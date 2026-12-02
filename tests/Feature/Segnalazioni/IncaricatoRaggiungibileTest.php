<?php

namespace Tests\Feature\Segnalazioni;

use App\Models\NotaSegnalazione;
use App\Models\Segnalazione;
use App\Models\User;
use App\Notifications\NotaDaEsternoNotification;
use App\Notifications\RispostaInformazioniNotification;
use App\Services\Segnalazioni\Incaricato;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Tests\TestCase;

/** Correzioni della review finale 1.0.23: incaricato raggiungibile, link per le ditte, testo su Telegram. */
class IncaricatoRaggiungibileTest extends TestCase
{
    use RefreshDatabase;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
    }

    private function utente(string $ruolo, array $attributi = []): User
    {
        $u = User::factory()->create($attributi);
        $u->syncRoles([$ruolo]);

        return $u;
    }

    private function segnalazione(array $attributi): Segnalazione
    {
        Segnalazione::$silenziaAvvisi = true;
        try {
            return Segnalazione::factory()->create($attributi + ['livello_priorita' => 2]);
        } finally {
            Segnalazione::$silenziaAvvisi = false;
        }
    }

    public function test_operaio_senza_email_ne_telegram_ricade_sul_comune(): void
    {
        $supervisore = $this->utente('gestore', ['supervisore_segnalazioni' => true]);
        $operaio = $this->utente('operaio', ['email' => '', 'telegram_chat_id' => null]);
        $s = $this->segnalazione(['id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $operaio->id]);

        $utenti = Incaricato::per($s)['utenti'];

        $this->assertFalse($utenti->contains('id', $operaio->id));
        $this->assertTrue($utenti->contains('id', $supervisore->id));
    }

    public function test_operaio_senza_email_ma_con_telegram_resta_lui(): void
    {
        $operaio = $this->utente('operaio', ['email' => '', 'telegram_chat_id' => '42']);
        $s = $this->segnalazione(['id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $operaio->id]);

        $this->assertSame([$operaio->id], Incaricato::per($s)['utenti']->pluck('id')->all());
    }

    public function test_ditta_riceve_link_di_accesso_spid(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 4]);
        $nota = NotaSegnalazione::create(['id_segnalazione' => $s->id_segnalazione, 'testo' => 'Aula 12', 'id_utente' => 1]);
        $ditta = $this->utente('impresa', ['auth_source' => 'spid']);
        $ufficio = (new AnonymousNotifiable)->route('mail', 'ufficio@ditta.it');
        $gestore = $this->utente('gestore');

        foreach ([new NotaDaEsternoNotification($s, $nota, 'Scuola'), new RispostaInformazioniNotification($s, 'Scuola', 'Aula 12')] as $n) {
            foreach ([$ditta, $ufficio] as $chi) {
                $this->assertSame(route('accesso'), $n->toMail($chi)->actionUrl, class_basename($n));
            }
            $this->assertSame(route('segnalazioni.show', $s->id_segnalazione), $n->toMail($gestore)->actionUrl);
        }
    }

    public function test_telegram_contiene_il_messaggio(): void
    {
        $s = $this->segnalazione(['id_stato_segnalazione' => 3]);
        $nota = NotaSegnalazione::create(['id_segnalazione' => $s->id_segnalazione, 'testo' => 'Il rubinetto perde ancora', 'id_utente' => 1]);
        $operaio = $this->utente('operaio', ['telegram_chat_id' => '42']);

        $this->assertStringContainsString('Il rubinetto perde ancora',
            (new NotaDaEsternoNotification($s, $nota, 'Scuola'))->toTelegram($operaio)['text']);
        $this->assertStringContainsString('Aula 12',
            (new RispostaInformazioniNotification($s, 'Scuola', 'Aula 12'))->toTelegram($operaio)['text']);
    }
}
