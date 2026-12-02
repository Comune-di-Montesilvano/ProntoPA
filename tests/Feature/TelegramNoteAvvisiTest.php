<?php

namespace Tests\Feature;

use App\Models\Appalto;
use App\Models\Impostazione;
use App\Models\Impresa;
use App\Models\NotaSegnalazione;
use App\Models\Segnalazione;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use App\Notifications\NotaDaEsternoNotification;
use App\Notifications\NuovaNotaSegnalazione;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** 1.0.25: una nota scritta dal bot vale come dal web: stessa visibilità, stessi avvisi subito. */
class TelegramNoteAvvisiTest extends TestCase
{
    use RefreshDatabase;

    private User $gestore;

    private User $operaio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        Impostazione::set('telegram_bot_token', '123:abc');
        Impostazione::set('telegram_webhook_secret', 's');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        Notification::fake();
        Cache::flush();

        $this->gestore = User::factory()->create(['telegram_chat_id' => '100', 'gestore_tutte_tipologie' => true]);
        $this->gestore->assignRole('gestore');
        $this->operaio = User::factory()->create(['telegram_chat_id' => '200']);
        $this->operaio->assignRole('operaio');
    }

    private function scrivi(string $chat, string $testo): void
    {
        $this->postJson('/api/telegram/webhook', ['message' => ['chat' => ['id' => $chat], 'text' => $testo]],
            ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    private function premi(string $chat, string $dati): void
    {
        $this->postJson('/api/telegram/webhook', ['callback_query' => ['id' => 'cb', 'data' => $dati, 'message' => ['chat' => ['id' => $chat]]]],
            ['X-Telegram-Bot-Api-Secret-Token' => 's'])->assertOk();
    }

    private function assegnataAllOperaio(): Segnalazione
    {
        Segnalazione::$silenziaAvvisi = true;
        $s = Segnalazione::factory()->create(['id_stato_segnalazione' => 3, 'id_operatore_assegnato' => $this->operaio->id]);
        Segnalazione::$silenziaAvvisi = false;
        StoricoStatoSegnalazione::create([
            'id_segnalazione' => $s->id_segnalazione, 'id_stato_segnalazione' => 3,
            'id_utente' => $this->gestore->id, 'id_utente_collegato' => 0, 'id_appalto' => 0,
            'data_registrazione' => now()->subHour(),
        ]);

        return $s;
    }

    public function test_nota_dell_operaio_dal_pulsante_avvisa_subito_il_gestore(): void
    {
        $s = $this->assegnataAllOperaio();

        $this->premi('200', 'txt:'.$s->id_segnalazione.':nota');
        $this->scrivi('200', 'Manca il pezzo, torno domani');

        $this->assertTrue(NotaSegnalazione::where('testo', 'Manca il pezzo, torno domani')->exists());
        Notification::assertSentTo($this->gestore, NotaDaEsternoNotification::class);
    }

    public function test_nota_dell_operaio_col_comando_avvisa_subito_il_gestore(): void
    {
        $s = $this->assegnataAllOperaio();

        $this->scrivi('200', '/note '.$s->id_segnalazione.' Serve elettricista');

        Notification::assertSentTo($this->gestore, NotaDaEsternoNotification::class);
    }

    public function test_nota_della_ditta_dal_bot_visibile_alla_ditta_e_al_gestore(): void
    {
        $impresa = Impresa::create(['ragione_sociale' => 'Ditta Bot', 'email' => 'd@example.com']);
        $appalto = Appalto::create(['id_impresa' => $impresa->id_impresa, 'descrizione' => 'M', 'valido' => true]);
        $ditta = User::factory()->create(['id_impresa' => $impresa->id_impresa, 'telegram_chat_id' => '300', 'auth_source' => 'spid']);
        $ditta->assignRole('impresa');
        $collega = User::factory()->create(['id_impresa' => $impresa->id_impresa, 'auth_source' => 'spid']);
        $collega->assignRole('impresa');
        Segnalazione::$silenziaAvvisi = true;
        $s = Segnalazione::factory()->create(['id_stato_segnalazione' => 4, 'id_appalto' => $appalto->id_appalto]);
        Segnalazione::$silenziaAvvisi = false;
        StoricoStatoSegnalazione::create([
            'id_segnalazione' => $s->id_segnalazione, 'id_stato_segnalazione' => 4,
            'id_utente' => $this->gestore->id, 'id_utente_collegato' => 0, 'id_appalto' => $appalto->id_appalto,
            'data_registrazione' => now()->subHour(),
        ]);

        $this->scrivi('300', '/note '.$s->id_segnalazione.' Intervento fissato per giovedì');

        $this->assertTrue((bool) NotaSegnalazione::where('testo', 'Intervento fissato per giovedì')->sole()->visibile_impresa);
        Notification::assertSentTo($this->gestore, NotaDaEsternoNotification::class);
        Notification::assertSentTo($collega, NuovaNotaSegnalazione::class);
    }

    public function test_nota_del_gestore_dal_bot_resta_interna_e_non_avvisa(): void
    {
        $s = $this->assegnataAllOperaio();

        $this->scrivi('100', '/note '.$s->id_segnalazione.' Da ricontrollare');

        $nota = NotaSegnalazione::where('testo', 'Da ricontrollare')->sole();
        $this->assertFalse((bool) $nota->visibile_web);
        Notification::assertNotSentTo($this->operaio, NotaDaEsternoNotification::class);
    }
}
