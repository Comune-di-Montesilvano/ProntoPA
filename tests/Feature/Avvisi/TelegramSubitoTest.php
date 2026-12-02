<?php

namespace Tests\Feature\Avvisi;

use App\Channels\TelegramChannel;
use App\Models\Azione;
use App\Models\NotaSegnalazione;
use App\Models\Segnalazione;
use App\Models\User;
use App\Notifications\FineLavoriNotification;
use App\Notifications\NotaDaEsternoNotification;
use App\Notifications\NuovaSegnalazioneNotification;
use App\Notifications\RichiestaInformazioniNotification;
use App\Notifications\RimandataAlGestoreNotification;
use App\Notifications\RispostaInformazioniNotification;
use App\Notifications\SollecitoNotification;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

/** 1.0.23: gli avvisi che partono subito arrivano anche su Telegram a chi l'ha collegato. */
class TelegramSubitoTest extends TestCase
{
    use RefreshDatabase;

    private Segnalazione $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        Segnalazione::$silenziaAvvisi = true;
        $this->s = Segnalazione::factory()->create(['id_stato_segnalazione' => 3, 'livello_priorita' => 2]);
        Segnalazione::$silenziaAvvisi = false;
    }

    private function utente(string $ruolo): User
    {
        $u = User::factory()->create(['telegram_chat_id' => '123']);
        $u->syncRoles([$ruolo]);

        return $u;
    }

    /** @return list<Notification> */
    private function immediate(): array
    {
        $nota = NotaSegnalazione::create(['id_segnalazione' => $this->s->id_segnalazione, 'testo' => 'Aula 12', 'id_utente' => 1]);

        return [
            new NotaDaEsternoNotification($this->s, $nota, 'Scuola Rodari'),
            new RispostaInformazioniNotification($this->s, 'Scuola Rodari', 'Aula 12'),
            new RichiestaInformazioniNotification($this->s, 'Quale aula?', now()->addDays(3)),
            new SollecitoNotification($this->s, 'aggiornare'),
            new RimandataAlGestoreNotification($this->s, 'Paolo Neri', 'Serve la ditta'),
            new FineLavoriNotification($this->s, $nota, 'Edil Adriatica'),
        ];
    }

    public function test_avvisi_immediati_anche_su_telegram(): void
    {
        $operaio = $this->utente('operaio');

        foreach ($this->immediate() as $notifica) {
            $this->assertContains(TelegramChannel::class, $notifica->via($operaio), class_basename($notifica));
            $this->assertNotSame('', $notifica->toTelegram($operaio)['text'] ?? '', class_basename($notifica));
        }
    }

    public function test_chi_non_usa_telegram_solo_email(): void
    {
        $segnalatore = $this->utente('segnalatore');

        foreach ($this->immediate() as $notifica) {
            $this->assertSame(['mail'], $notifica->via($segnalatore), class_basename($notifica));
        }
    }

    public function test_nuova_su_telegram_solo_se_urgente(): void
    {
        $gestore = $this->utente('gestore');

        $this->assertSame(['mail'], (new NuovaSegnalazioneNotification($this->s))->via($gestore));

        $this->s->update(['livello_priorita' => 4]);
        $this->assertContains(TelegramChannel::class, (new NuovaSegnalazioneNotification($this->s->fresh()))->via($gestore));
    }
}
